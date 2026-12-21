<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserDisabledEvent;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * UserManager votes UserVoter for an explicit actor, checks without any effect, changes the account state and the
 * chroot of users and deletes them, never leaving no active superadmin and never deleting the account of the actor.
 */
final class UserManagerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'];
    private const array SUPERADMIN_ROLES = ['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER'];

    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $doctrine = static::getContainer()->get('doctrine');
        if (!$this->em()->isOpen()) {
            $doctrine->resetManager();
        }
        $em = $this->em();
        $em->clear();
        // Users first (they reference chroot nodes), then nodes.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testActorWithoutRightIsDenied(): void
    {
        $target = $this->createUser();
        $backendUser = $this->actor(['ROLE_BACKEND_USER']);
        $manager = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']);
        foreach ([
            'security' => fn () => $this->manager()->checkUpdateSecurity($backendUser, $target, UserSecurityInput::fromUser($target)),
            'chroot' => fn () => $this->manager()->checkUpdateChroot($manager, $target, null),
            'delete without the deletion role' => fn () => $this->manager()->checkDelete($manager, $target),
            'delete a superadmin' => fn () => $this->manager()->checkDelete($this->actor(self::MANAGER_ROLES), $this->createUser(self::SUPERADMIN_ROLES)),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $target = $this->createUser();
        $actor = $this->actor(self::SUPERADMIN_ROLES, readOnly: true);
        $input = UserSecurityInput::fromUser($target);
        $input->enabled = false;
        $node = $this->createNode();

        self::assertSame(
            [sprintf('users/%d/enabled', $target->getId()) => ['from' => true, 'to' => false]],
            $this->manager()->checkUpdateSecurity($actor, $target, $input)->changes,
        );
        self::assertSame(
            [sprintf('users/%d/chroot', $target->getId()) => ['from' => null, 'to' => $node->getId()]],
            $this->manager()->checkUpdateChroot($actor, $target, $node)->changes,
        );
        self::assertTrue($this->manager()->checkDelete($actor, $target)->isValid());
        foreach ([
            fn () => $this->manager()->updateSecurity($actor, $target, $input),
            fn () => $this->manager()->updateChroot($actor, $target, $node),
            fn () => $this->manager()->delete($actor, $target),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }

        $stored = $this->reload($target);
        self::assertNotNull($stored);
        self::assertTrue($stored->isEnabled());
        self::assertNull($stored->getChroot());
    }

    public function testUpdateSecurityRevokesTokensInTheTransaction(): void
    {
        $target = $this->createUser();
        $token = $this->issueToken($target);
        $events = self::collectEvents(UserDisabledEvent::class);
        $actor = $this->actor(self::MANAGER_ROLES);
        $input = UserSecurityInput::fromUser($target);
        $input->enabled = false;
        $input->expiresAt = new \DateTime('+1 year');

        $check = $this->manager()->checkUpdateSecurity($actor, $target, $input);
        self::assertSame([
            sprintf('users/%d/enabled', $target->getId()),
            sprintf('users/%d/expiresAt', $target->getId()),
        ], array_keys($check->changes));
        self::assertCount(0, $events, 'a check dispatches nothing');

        // Rolled back: nothing is changed, the token is kept.
        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $target, $input): void {
                $this->manager()->updateSecurity($actor, $target, $input);
                throw new \RuntimeException('rolled back');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNull($this->revokedAt($token));
        $target = $this->reload($target);
        self::assertNotNull($target);
        self::assertTrue($target->isEnabled());
        // Dispatched during the rolled-back flush too.
        $events->exchangeArray([]);

        $this->manager()->updateSecurity($actor, $target, $input);
        self::assertFalse($this->reload($target)?->isEnabled());
        self::assertNotNull($this->revokedAt($token));
        self::assertCount(1, $events);
    }

    public function testChrootIsChangedBySuperAdminsOnly(): void
    {
        $target = $this->createUser();
        $node = $this->createNode();
        $superAdmin = $this->actor(self::SUPERADMIN_ROLES);

        $this->manager()->updateChroot($superAdmin, $target, $node);
        self::assertSame($node->getId(), $this->reload($target)?->getChroot()?->getId());
        $target = $this->reload($target);
        self::assertNotNull($target);
        self::assertSame([], $this->manager()->checkUpdateChroot($superAdmin, $target, $node)->changes, 'unchanged');

        $this->manager()->updateChroot($superAdmin, $target, null);
        self::assertNull($this->reload($target)?->getChroot());
    }

    public function testChrootIsNeverWiderThanTheActorOwn(): void
    {
        $target = $this->createUser();
        $chroot = $this->createNode();
        $outside = $this->createNode();
        $chrooted = $this->actor(self::SUPERADMIN_ROLES);
        $actorUser = $chrooted->token?->getUser();
        self::assertInstanceOf(User::class, $actorUser);
        $actorUser->setChroot($chroot);

        $this->manager()->updateChroot($chrooted, $target, $chroot);
        $target = $this->reload($target);
        self::assertNotNull($target);
        self::assertSame($chroot->getId(), $target->getChroot()?->getId());

        $check = $this->manager()->checkUpdateChroot($chrooted, $target, null);
        self::assertSame(['user.chroot.wider_than_own'], array_map(fn ($violation) => $violation->getMessageTemplate(), iterator_to_array($check->violations)));
        try {
            $this->manager()->updateChroot($chrooted, $target, null);
            self::fail('A chrooted actor removed a chroot.');
        } catch (ValidationFailedException) {
        }
        $this->expectException(AccessDeniedException::class);
        $this->manager()->checkUpdateChroot($chrooted, $target, $outside);
    }

    public function testOwnAccountIsDeletedOnlyByTheSystem(): void
    {
        $manager = $this->createUser(self::MANAGER_ROLES);
        $actor = Actor::fromToken(new UsernamePasswordToken($manager, 'main', $manager->getRoles()));

        $check = $this->manager()->checkDelete($actor, $manager);
        self::assertSame('user.cannot_delete_own_account', $check->violations[0]?->getMessageTemplate());
        try {
            $this->manager()->delete($actor, $manager);
            self::fail('Deleting its own account must be refused.');
        } catch (ValidationFailedException) {
        }

        $id = $manager->getId();
        $this->manager()->delete(Actor::system(), $manager);
        self::assertNull($this->em()->find(User::class, $id));
    }

    public function testLastActiveSuperAdminIsKept(): void
    {
        $first = $this->createUser(self::SUPERADMIN_ROLES);
        $second = $this->createUser(self::SUPERADMIN_ROLES);

        // A deleted entity loses its id, even when the deletion is rolled back.
        $ids = [$first->getId(), $second->getId()];
        $this->withOnlySuperAdmins([$first, $second], function () use ($first, $second, $ids): void {
            $actor = Actor::system();
            self::assertSame(2, static::getContainer()->get(UserRepository::class)->countActiveSuperAdmins());
            // Another active superadmin is left.
            self::assertTrue($this->manager()->checkDelete($actor, $first)->isValid());

            // Bulk deletion of both: the second deletion is refused and nothing is deleted.
            try {
                static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $first, $second): void {
                    $this->manager()->delete($actor, $first);
                    $this->manager()->delete($actor, $second);
                });
                self::fail('Deleting every superadmin must be refused.');
            } catch (ValidationFailedException $exception) {
                self::assertSame('user.last_active_superadmin', $exception->getViolations()[0]?->getMessageTemplate());
            }
            self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM users WHERE id IN (?, ?)', $ids));
        });
        $first = $this->em()->find(User::class, $ids[0]);
        self::assertNotNull($first);

        $this->withOnlySuperAdmins([$first], function () use ($first): void {
            $actor = $this->actor(self::SUPERADMIN_ROLES);
            foreach ([
                'disabled' => fn (UserSecurityInput $input) => $input->enabled = false,
                'locked' => fn (UserSecurityInput $input) => $input->locked = true,
                'expired' => fn (UserSecurityInput $input) => $input->expiresAt = new \DateTime('-1 minute'),
            ] as $label => $change) {
                $input = UserSecurityInput::fromUser($first);
                $change($input);
                self::assertSame(
                    'user.last_active_superadmin',
                    $this->manager()->checkUpdateSecurity($actor, $first, $input)->violations[0]?->getMessageTemplate(),
                    $label,
                );
            }
            // Credentials expiration or a future account expiration keep the account active.
            $input = UserSecurityInput::fromUser($first);
            $input->expiresAt = new \DateTime('+1 day');
            $input->credentialsExpiresAt = new \DateTime('-1 day');
            self::assertTrue($this->manager()->checkUpdateSecurity($actor, $first, $input)->isValid());
            self::assertFalse($this->manager()->checkDelete(Actor::system(), $first)->isValid());

            // The console is refused too.
            $application = new Application(self::$kernel ?? self::bootKernel());
            foreach (['users:delete', 'users:disable', 'users:lock', 'users:expire'] as $command) {
                $tester = new CommandTester($application->find($command));
                self::assertSame(1, $tester->execute(['username' => $first->getUsername()], ['interactive' => false]), $command);
                self::assertMatchesRegularExpression('/active superadmin|super-administrateur actif/', $tester->getDisplay(), $command);
            }
        });
        self::assertTrue($this->reload($first)?->isEnabled());
    }

    public function testInactivePurgeKeepsTheLastActiveSuperAdmin(): void
    {
        $role = 'ROLE_PURGE_'.strtoupper(bin2hex(random_bytes(4)));
        $first = $this->createUser([...self::SUPERADMIN_ROLES, $role]);
        $second = $this->createUser([...self::SUPERADMIN_ROLES, $role]);

        $ids = [$first->getId(), $second->getId()];
        $this->withOnlySuperAdmins([$first, $second], function () use ($ids, $role): void {
            $this->em()->getConnection()->executeStatement(
                'UPDATE users SET created_at = ? WHERE id IN (?, ?)',
                ['2000-01-01 00:00:00', ...$ids],
            );
            $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:inactive'));

            self::assertSame(1, $tester->execute(['--purge' => true, '--role' => $role], ['interactive' => false]));
            self::assertStringContainsString('No user has been deleted.', $tester->getDisplay());
            self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM users WHERE id IN (?, ?)', $ids));
        });
    }

    public function testRozierSecurityPageDisablesTheUser(): void
    {
        $target = $this->createUser();
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().'/security');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name^="user_security[chroot]"]'), 'only superadmins change a chroot');
        $form = $crawler->filter('form[name="user_security"]')->form();
        $form['user_security[enabled]']->untick();
        $this->client->submit($form);

        self::assertResponseRedirects('/rz-admin/users/edit/'.$target->getId().'/security');
        self::assertFalse($this->reload($target)?->isEnabled());

        $this->client->loginUser($this->createUser(self::SUPERADMIN_ROLES), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().'/security');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[name^="user_security[chroot]"]')->count());
    }

    public function testRozierRefusesToDeleteOwnAccount(): void
    {
        $manager = $this->createUser(self::MANAGER_ROLES);
        $this->client->loginUser($manager, 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/delete/'.$manager->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('article.content-delete form')->form());
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->reload($manager));
    }

    public function testRozierDeletesUsersInBulkOrNotAtAll(): void
    {
        $superAdmin = $this->createUser(self::SUPERADMIN_ROLES);
        $target = $this->createUser();
        $other = $this->createUser();
        $this->client->loginUser($superAdmin, 'main');

        // Its own account rolls the whole bulk deletion back.
        $this->submitBulk('/rz-admin/users/bulk-delete', 'bulk-delete', [$target->getId(), $superAdmin->getId()]);
        self::assertResponseRedirects('/rz-admin/users');
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull($this->reload($target));
        self::assertNotNull($this->reload($superAdmin));

        $this->submitBulk('/rz-admin/users/bulk-delete', 'bulk-delete', [$target->getId(), $other->getId()]);
        self::assertResponseRedirects('/rz-admin/users');
        self::assertNull($this->reload($target));
        self::assertNull($this->reload($other));
    }

    /**
     * Runs $test while $superAdmins are the only active superadmins: every other user is locked in a transaction
     * rolled back afterward.
     *
     * @param list<User>       $superAdmins
     * @param \Closure(): void $test
     */
    private function withOnlySuperAdmins(array $superAdmins, \Closure $test): void
    {
        $ids = array_map(fn (User $user) => (int) $user->getId(), $superAdmins);
        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($ids, $test): void {
                $this->em()->getConnection()->executeStatement(
                    sprintf('UPDATE users SET locked = 1 WHERE id NOT IN (%s)', implode(',', $ids)),
                );
                $test();
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException $exception) {
            if ('rolled back' !== $exception->getMessage()) {
                throw $exception;
            }
        }
        static::getContainer()->get('doctrine')->resetManager();
    }

    private function submitBulk(string $path, string $formName, array $ids): void
    {
        // The listing renders every bulk form, with the CSRF token shared by its confirmation form.
        $crawler = $this->client->request('GET', '/rz-admin/users');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter(sprintf('input[name="%s[_token]"]', $formName))->attr('value');
        $this->client->request('POST', $path, [$formName => ['id' => json_encode($ids), '_token' => $token]]);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles = ['ROLE_BACKEND_USER']): User
    {
        $user = new User();
        $user->setUsername('user-manager-'.bin2hex(random_bytes(5)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createNode(): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);
        $node = $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode();
        $this->em()->flush();
        // Removed after the users that reference it.
        array_unshift($this->created, [Node::class, (int) $node->getId()]);

        return $node;
    }

    private function issueToken(User $user): int
    {
        return (int) static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'test', ApiTokenOrigin::CONSOLE)['token']->getId();
    }

    private function revokedAt(int $tokenId): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$tokenId]);
    }

    private function reload(User $user): ?User
    {
        $this->em()->clear();

        return $this->em()->find(User::class, $user->getId());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername('user-manager-actor-'.uniqid());
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): UserManager
    {
        return static::getContainer()->get(UserManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
