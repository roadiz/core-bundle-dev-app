<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use OTPHP\TOTP;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserTwoFactorChangedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use RZ\Roadiz\TwoFactorBundle\Security\TwoFactorResetter;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TwoFactorResetter votes USER_EDIT_SECURITY for an explicit actor, checks without any effect, removes the
 * two-factor authentication in one transaction (revoking personal tokens), logs it and notifies the user after the
 * commit only. Rozier links the security page of a user with two-factor authentication to a confirmation page.
 */
final class TwoFactorResetterTest extends WebTestCase
{
    use EffectsCollectorTrait;
    use MailerAssertionsTrait;

    private const array MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'];

    private KernelBrowser $client;
    private TestHandler $logs;

    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->logs = new TestHandler();
        $logger = static::getContainer()->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->logs);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach ($this->created as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testActorWithoutRightIsDenied(): void
    {
        $target = $this->createUser(twoFactor: true);
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN'], twoFactor: true);
        $manager = $this->createUser(self::MANAGER_ROLES, twoFactor: true);
        foreach ([
            'no user right' => [$this->actor(['ROLE_BACKEND_USER']), $target],
            'superadmin target' => [$this->actor(self::MANAGER_ROLES), $superAdmin],
            'own account' => [$this->actorFor($manager), $manager],
        ] as $label => [$actor, $user]) {
            try {
                $this->resetter()->checkReset($actor, $user);
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        // A superadmin resets its own account.
        self::assertTrue($this->resetter()->checkReset($this->actorFor($superAdmin), $superAdmin)->isValid());
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $target = $this->createUser(twoFactor: true);
        $actor = $this->actor(self::MANAGER_ROLES, readOnly: true);

        $check = $this->resetter()->checkReset($actor, $target);
        self::assertTrue($check->isValid());
        self::assertSame(
            [sprintf('users/%s/twoFactorAuthentication', $target->getId()) => ['from' => true, 'to' => false]],
            $check->changes,
        );
        self::assertCount(2, $check->warnings, 'tokens revoked, user notified');

        try {
            $this->resetter()->reset($actor, $target);
            self::fail('A read-only actor must not reset.');
        } catch (ReadOnlyActorException) {
        }

        self::assertTrue($this->hasTwoFactor($target));
        self::assertEmailCount(0);
        self::assertFalse($this->logs->hasInfoThatContains((string) $target->getUsername()));
    }

    public function testUserWithoutTwoFactorIsAViolation(): void
    {
        $target = $this->createUser();
        $actor = $this->actor(self::MANAGER_ROLES);

        $check = $this->resetter()->checkReset($actor, $target);
        self::assertFalse($check->isValid());
        self::assertSame('user.two_factor.not_configured', $check->violations[0]?->getMessageTemplate());
        $this->expectException(ValidationFailedException::class);
        $this->resetter()->reset($actor, $target);
    }

    public function testResetRevokesTokensLogsAndNotifiesAfterTheCommit(): void
    {
        $target = $this->createUser(twoFactor: true);
        $token = $this->issueToken($target);
        $events = self::collectEvents(UserTwoFactorChangedEvent::class);
        $actor = $this->actor(self::MANAGER_ROLES);

        static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $target, $events, $token): void {
            $this->resetter()->reset($actor, $target);
            self::assertCount(1, $events, 'dispatched in the transaction');
            self::assertFalse($events[0]->isEnabled());
            self::assertNotNull($this->revokedAt($token), 'revoked in the transaction');
            self::assertEmailCount(0, message: 'Not before the commit.');
        });

        self::assertFalse($this->hasTwoFactor($target));
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', (string) $target->getEmail());
        self::assertEmailTextBodyContains($email, (string) $target->getUsername());
        self::assertTrue($this->logs->hasInfoThatContains((string) $target->getUsername()));
    }

    public function testRolledBackResetKeepsTwoFactorAndTokens(): void
    {
        $target = $this->createUser(twoFactor: true);
        $token = $this->issueToken($target);
        $actor = $this->actor(self::MANAGER_ROLES);

        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $target): void {
                $this->resetter()->reset($actor, $target);
                throw new \RuntimeException('rolled back');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }

        static::getContainer()->get('doctrine')->resetManager();
        self::assertTrue($this->hasTwoFactor($target));
        self::assertNull($this->revokedAt($token));
        self::assertEmailCount(0);
    }

    public function testConsoleCommandResetsAsSystem(): void
    {
        $target = $this->createUser(twoFactor: true);
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:2fa:disable'));

        $tester->execute(['username' => $target->getUsername()]);
        $tester->assertCommandIsSuccessful();
        self::assertFalse($this->hasTwoFactor($target));
        self::assertEmailCount(1);
        self::assertTrue($this->logs->hasInfoThatContains((string) $target->getUsername()));

        self::assertSame(1, $tester->execute(['username' => $target->getUsername()]), 'nothing left to reset');
    }

    public function testRozierSecurityPageLinksToTheResetPage(): void
    {
        $withTwoFactor = $this->createUser(twoFactor: true);
        $withoutTwoFactor = $this->createUser();
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');
        $resetUrl = '/rz-admin/users/edit/'.$withTwoFactor->getId().'/two-factor/reset';

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$withTwoFactor->getId().'/security');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="'.$resetUrl.'"]'));

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$withoutTwoFactor->getId().'/security');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href$="/two-factor/reset"]'));

        $crawler = $this->client->request('GET', $resetUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.uk-alert-warning'));
        self::assertTrue($this->hasTwoFactor($withTwoFactor), 'showing the page changes nothing');

        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects('/rz-admin/users/edit/'.$withTwoFactor->getId().'/security');
        self::assertFalse($this->hasTwoFactor($withTwoFactor));
        self::assertEmailCount(1);

        // Already reset: the confirmation shows the violation.
        $crawler = $this->client->request('GET', $resetUrl);
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression(
            '/does not have two-factor authentication|n’a pas de double-authentification/',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testRozierResetPageIsDeniedOnOwnAccountAndSuperAdmin(): void
    {
        $manager = $this->createUser(self::MANAGER_ROLES);
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN'], twoFactor: true);
        $this->client->loginUser($manager, 'main');

        foreach ([$manager, $superAdmin] as $user) {
            $this->client->request('GET', '/rz-admin/users/edit/'.$user->getId().'/two-factor/reset');
            self::assertResponseStatusCodeSame(403);
        }
        self::assertTrue($this->hasTwoFactor($superAdmin));
    }

    public function testDisableOwnRevokesTokensAndLogsWithoutNotifying(): void
    {
        $user = $this->createUser(twoFactor: true);
        $token = $this->issueToken($user);

        foreach ([$this->actorFor($this->createUser()), Actor::system()] as $actor) {
            try {
                $this->resetter()->disableOwn($actor, $user);
                self::fail('Only the user disables their own two-factor authentication.');
            } catch (AccessDeniedException) {
            }
        }
        self::assertTrue($this->hasTwoFactor($user));

        $this->resetter()->disableOwn($this->actorFor($user), $user);
        self::assertFalse($this->hasTwoFactor($user));
        self::assertNotNull($this->revokedAt($token));
        self::assertTrue($this->logs->hasInfoThatContains((string) $user->getUsername()));
        self::assertEmailCount(0);
    }

    public function testRozierDisablePageDisablesOwnTwoFactor(): void
    {
        $user = $this->createUser(twoFactor: true);
        $token = $this->issueToken($user);
        $this->client->loginUser($user, 'main');

        $crawler = $this->client->request('GET', '/rz-admin/two-factor/disable');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects('/rz-admin/two-factor');

        self::assertFalse($this->hasTwoFactor($user));
        self::assertNotNull($this->revokedAt($token));
        self::assertTrue($this->logs->hasInfoThatContains((string) $user->getUsername()));
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles = ['ROLE_BACKEND_USER'], bool $twoFactor = false): User
    {
        $user = new User();
        $user->setUsername('2fa_reset_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles($roles);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $user->setEnabled(true);
        $this->em()->persist($user);
        if ($twoFactor) {
            $twoFactorUser = new TwoFactorUser();
            $twoFactorUser->setUser($user);
            $twoFactorUser->setSecret(TOTP::create()->getSecret());
            $twoFactorUser->setActivatedAt(new \DateTime());
            $this->em()->persist($twoFactorUser);
        }
        $this->em()->flush();
        $this->created[] = (int) $user->getId();

        return $user;
    }

    private function hasTwoFactor(User $user): bool
    {
        return false !== $this->em()->getConnection()->fetchOne('SELECT 1 FROM two_factor_users WHERE user_id = ?', [$user->getId()]);
    }

    private function issueToken(User $user): int
    {
        return (int) static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'test', ApiTokenOrigin::CONSOLE)['token']->getId();
    }

    private function revokedAt(int $tokenId): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT revoked_at FROM api_tokens WHERE id = ?', [$tokenId]);
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername('2fa_actor_'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function actorFor(User $user): Actor
    {
        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function resetter(): TwoFactorResetter
    {
        return static::getContainer()->get(TwoFactorResetter::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
