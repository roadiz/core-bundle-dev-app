<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use App\Tests\Helper\PersonaClientTrait;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserJoinedGroupEvent;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserDetailsInput;
use RZ\Roadiz\CoreBundle\User\UserInput;
use RZ\Roadiz\CoreBundle\User\UserManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * UserManager creates users and changes their identifiers, password and details: groups and chroot never elevate the
 * new user beyond its creator, chrooted managers only invite, its own credentials need the current password, and no
 * password is ever echoed back.
 */
final class UserManagerEditTest extends WebTestCase
{
    use DoctrineTrait;
    use EffectsCollectorTrait;
    use MailerAssertionsTrait;
    use PersonaClientTrait;

    private const string PASSWORD = 'Kv7#pQ2!mZx9Lw4$';
    private const string NEW_PASSWORD = 'Rt5&hN8@cYb3Qe6!';
    private const array MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'];

    private KernelBrowser $client;
    private TestHandler $logs;

    /** @var list<array{class-string, int}> */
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
        static::getContainer()->get('doctrine')->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCreationNeverAssignsAGroupBeyondTheActorRoles(): void
    {
        $group = new Group();
        $group->setName('user-manager-edit-'.uniqid());
        $group->setRoles(['ROLE_SUPERADMIN']);
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];
        $input = new UserInput($this->uniqueEmail(), 'new-'.uniqid());

        try {
            $this->manager()->checkCreate($this->actorFor($this->createUser(self::MANAGER_ROLES)), $input, [$group]);
            self::fail('A group holding roles the actor lacks is not assigned.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $joined = self::collectEvents(UserJoinedGroupEvent::class);
        $user = $this->manager()->create(Actor::system(), $input, [$group]);
        $this->created[] = [User::class, (int) $user->getId()];
        self::assertSame([$group], $user->getGroups()->toArray());
        self::assertCount(1, $joined);
        self::assertSame($group, $joined[0]->getGroup());
    }

    public function testChrootedManagerOnlyInvitesUsersInsideItsChroot(): void
    {
        $chroot = $this->createNode();
        $manager = $this->createUser(self::MANAGER_ROLES, $chroot);
        $actor = $this->actorFor($manager);

        $withPassword = $this->manager()->checkCreate($actor, new UserInput($this->uniqueEmail(), 'new-'.uniqid(), plainPassword: self::PASSWORD));
        self::assertSame(['plainPassword'], $this->paths($withPassword->violations));

        $input = new UserInput($this->uniqueEmail(), 'new-'.uniqid());
        $check = $this->manager()->checkCreate($actor, $input);
        self::assertTrue($check->isValid());
        self::assertCount(1, $check->warnings);
        self::assertSame(['from' => null, 'to' => $chroot->getId()], $check->changes['users/new/chroot']);
        self::assertEmailCount(0);

        $user = $this->manager()->create($actor, $input);
        $this->created[] = [User::class, (int) $user->getId()];
        self::assertSame($chroot->getId(), $user->getChroot()?->getId());
        self::assertSame('', $user->getPassword());
        self::assertNotNull($user->getConfirmationToken());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', $input->email);

        // Nor does it change the credentials of another user.
        $other = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $change = UserInput::fromUser($other);
        $change->email = $this->uniqueEmail();
        self::assertFalse($this->manager()->checkUpdate($actor, $other, $change)->isValid());
    }

    public function testRolledBackCreationSendsNoInvitation(): void
    {
        $input = new UserInput($this->uniqueEmail(), 'new-'.uniqid());
        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($input): void {
                $this->manager()->create(Actor::system(), $input);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException $exception) {
            self::assertSame('rolled back', $exception->getMessage());
        }

        self::assertEmailCount(0);
    }

    public function testConsoleCreationGeneratesAndDisplaysAPasswordWithoutInvitation(): void
    {
        $generated = 'console-'.uniqid();
        $tester = $this->commandTester('users:create');
        self::assertSame(0, $tester->execute(['username' => $generated, '--email' => $generated.'@example.test'], ['interactive' => false]));
        self::assertMatchesRegularExpression('/Password: (\S+)/', $tester->getDisplay());
        preg_match('/Password: (\S+)/', $tester->getDisplay(), $matches);

        $withPassword = 'console-'.uniqid();
        self::assertSame(0, $this->commandTester('users:create')->execute([
            'username' => $withPassword,
            '--email' => $withPassword.'@example.test',
            '--plain-password' => self::PASSWORD,
            '--back-end' => true,
        ], ['interactive' => false]));
        self::assertEmailCount(0);

        $this->em()->clear();
        foreach ([$generated, $withPassword] as $username) {
            $user = $this->em()->getRepository(User::class)->findOneBy(['username' => $username]);
            self::assertInstanceOf(User::class, $user);
            $this->created[] = [User::class, (int) $user->getId()];
            self::assertNull($user->getConfirmationToken());
        }
        $user = $this->em()->getRepository(User::class)->findOneBy(['username' => $generated]);
        self::assertTrue(password_verify($matches[1], (string) $user?->getPassword()));
        $user = $this->em()->getRepository(User::class)->findOneBy(['username' => $withPassword]);
        self::assertTrue(password_verify(self::PASSWORD, (string) $user?->getPassword()));
        self::assertSame(['ROLE_BACKEND_USER'], $user?->getUserRoles());

        self::assertSame(1, $this->commandTester('users:create')->execute(['username' => 'console-'.uniqid(), '--email' => $generated.'@example.test'], ['interactive' => false]));
    }

    public function testOwnCredentialsRequireTheCurrentPassword(): void
    {
        $user = $this->createUser(['ROLE_BACKEND_USER'], password: self::PASSWORD);
        $actor = $this->actorFor($user);

        $locale = UserInput::fromUser($user);
        $locale->locale = 'fr';
        self::assertTrue($this->manager()->checkUpdate($actor, $user, $locale)->isValid());

        foreach (['plainPassword' => self::NEW_PASSWORD, 'email' => $this->uniqueEmail(), 'username' => 'renamed-'.uniqid()] as $field => $value) {
            $input = UserInput::fromUser($user);
            $input->{$field} = $value;
            self::assertSame(['currentPassword'], $this->paths($this->manager()->checkUpdate($actor, $user, $input)->violations), $field);
            // Only the write compares the password: a check has no effect, so it cannot count attempts.
            $input->currentPassword = 'wrong';
            self::assertTrue($this->manager()->checkUpdate($actor, $user, $input)->isValid(), $field);
            try {
                $this->manager()->update($actor, $user, $input);
                self::fail('A wrong current password is refused.');
            } catch (ValidationFailedException $exception) {
                self::assertSame(['currentPassword'], $this->paths($exception->getViolations()), $field);
            }
        }
        self::assertTrue($this->logs->hasWarningThatContains($user->getUsername()));

        $input = UserInput::fromUser($user);
        $input->username = 'renamed-'.uniqid();
        $input->currentPassword = self::PASSWORD;
        $this->manager()->update($actor, $user, $input);
        $this->em()->clear();
        self::assertSame($input->username, $this->em()->find(User::class, $user->getId())?->getUsername());
    }

    /**
     * Accounts without password (single sign-on) cannot prove it: they need a recent login in the current session,
     * never the one of who impersonates them.
     */
    public function testOwnCredentialsWithoutPasswordNeedARecentLogin(): void
    {
        $sso = $this->createUser(['ROLE_BACKEND_USER'], password: '');
        $input = UserInput::fromUser($sso);
        $input->plainPassword = self::NEW_PASSWORD;
        $actor = $this->actorFor($sso);

        self::assertSame(['currentPassword'], $this->paths($this->manager()->checkUpdate($actor, $sso, $input)->violations), 'no request');
        self::assertTrue($this->manager()->checkUpdate(Actor::system(), $sso, $input)->isValid());

        $uri = '/rz-admin/users/edit/'.$sso->getId();
        $change = function () use ($uri): void {
            $crawler = $this->client->request('GET', $uri);
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form#edit-user-form')->form([
                'user[plainPassword][first]' => self::NEW_PASSWORD,
                'user[plainPassword][second]' => self::NEW_PASSWORD,
            ]));
        };

        self::loginRecently($this->client, $sso, time() - 6 * 60);
        $change();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form#edit-user-form .uk-alert-danger');

        $superAdmin = $this->createUser(['ROLE_SUPERADMIN']);
        self::loginRecently($this->client, $sso, token: new SwitchUserToken($sso, 'main', $sso->getRoles(), new UsernamePasswordToken($superAdmin, 'main', $superAdmin->getRoles())));
        $change();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
        self::assertSame('', $this->storedPassword($sso));

        self::loginRecently($this->client, $sso);
        $change();
        self::assertResponseRedirects();
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedPassword($sso)));
    }

    public function testRozierShowsAndLimitsWrongCurrentPasswords(): void
    {
        $user = $this->createUser(['ROLE_BACKEND_USER'], password: self::PASSWORD);
        $this->client->loginUser($user, 'main');
        $submit = function (string $password) use ($user): void {
            $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$user->getId());
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form#edit-user-form')->form([
                'user[currentPassword]' => $password,
                'user[plainPassword][first]' => self::NEW_PASSWORD,
                'user[plainPassword][second]' => self::NEW_PASSWORD,
            ]));
        };

        for ($i = 0; $i < 5; ++$i) {
            $submit('wrong');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('form#edit-user-form .uk-alert-danger', 'password');
        }
        $submit(self::PASSWORD);
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
        self::assertTrue(password_verify(self::PASSWORD, $this->storedPassword($user)));
    }

    private function storedPassword(User $user): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT password FROM users WHERE id = ?', [$user->getId()]);
    }

    public function testThirdPartyPasswordChangeIsNotifiedAndNeverEchoed(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER'], password: self::PASSWORD);
        $actor = $this->actorFor($this->createUser(self::MANAGER_ROLES));

        $weak = UserInput::fromUser($target);
        $weak->plainPassword = 'short-secret';
        $check = $this->manager()->checkUpdate($actor, $target, $weak);
        self::assertContains('plainPassword', $this->paths($check->violations));
        foreach ($check->violations as $violation) {
            self::assertNull($violation->getInvalidValue());
            self::assertNull($violation->getRoot());
        }
        self::assertStringNotContainsString('short-secret', serialize([$check->changes, $check->warnings, $this->messages($check->violations)]));
        try {
            $this->manager()->update($actor, $target, $weak);
            self::fail('A weak password is refused.');
        } catch (ValidationFailedException $exception) {
            self::assertStringNotContainsString('short-secret', $exception->getMessage().$exception->getViolations());
        }

        $input = UserInput::fromUser($target);
        $input->plainPassword = self::NEW_PASSWORD;
        $check = $this->manager()->checkUpdate($actor, $target, $input);
        self::assertSame(['from' => null, 'to' => null], $check->changes['users/'.$target->getId().'/password']);
        $this->manager()->update($actor, $target, $input);

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', (string) $target->getEmail());
        $this->em()->clear();
        $reloaded = $this->em()->find(User::class, $target->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertTrue(password_verify(self::NEW_PASSWORD, $reloaded->getPassword()));
        foreach ($this->logs->getRecords() as $record) {
            self::assertStringNotContainsString(self::NEW_PASSWORD, $record->message.json_encode($record->context));
        }
    }

    public function testRozierPasswordErrorsNeverEchoThePassword(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form#edit-user-form')->form([
            'user[plainPassword][first]' => 'short-secret',
            'user[plainPassword][second]' => 'short-secret',
        ]));

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('short-secret', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
    }

    public function testIdentifiersAreUniqueAcrossCaseAndAccountsButNotAgainstThemselves(): void
    {
        $existing = $this->createUser(['ROLE_BACKEND_USER']);
        $actor = Actor::system();

        $sameEmail = new UserInput(strtoupper((string) $existing->getEmail()), 'new-'.uniqid());
        self::assertSame(['email'], $this->paths($this->manager()->checkCreate($actor, $sameEmail)->violations));
        $sameUsername = new UserInput($this->uniqueEmail(), strtoupper($existing->getUsername()));
        self::assertSame(['username'], $this->paths($this->manager()->checkCreate($actor, $sameUsername)->violations));
        $accented = $this->createUser(['ROLE_BACKEND_USER']);
        $accented->setUsername('élodie-'.uniqid());
        $this->em()->flush();
        $withoutAccent = new UserInput($this->uniqueEmail(), str_replace('é', 'e', $accented->getUsername()));
        self::assertSame(['username'], $this->paths($this->manager()->checkCreate($actor, $withoutAccent)->violations));

        // Users log in with their username or their email.
        $usernameAsOtherEmail = new UserInput($this->uniqueEmail(), (string) $existing->getEmail());
        self::assertSame(['username'], $this->paths($this->manager()->checkCreate($actor, $usernameAsOtherEmail)->violations));
        $existing->setUsername('login-'.uniqid().'@example.test');
        $this->em()->flush();
        $emailAsOtherUsername = new UserInput($existing->getUsername(), 'new-'.uniqid());
        self::assertSame(['email'], $this->paths($this->manager()->checkCreate($actor, $emailAsOtherUsername)->violations));

        $own = UserInput::fromUser($existing);
        $own->email = strtoupper($own->email);
        self::assertTrue($this->manager()->checkUpdate($actor, $existing, $own)->isValid());
    }

    public function testDetailsAreValidatedAndVotedSeparately(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER']);
        $input = UserDetailsInput::fromUser($target);
        $input->firstName = str_repeat('a', 251);
        self::assertSame(['firstName'], $this->paths($this->manager()->checkUpdateDetails(Actor::system(), $target, $input)->violations));

        try {
            $this->manager()->checkUpdateDetails($this->actorFor($this->createUser(['ROLE_BACKEND_USER'])), $target, $input);
            self::fail('Details of another user need USER_EDIT_DETAIL.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $input->firstName = 'Ada';
        $input->pictureUrl = 'https://example.test/picture.png';
        $this->manager()->updateDetails($this->actorFor($target), $target, $input);
        $this->em()->clear();
        $reloaded = $this->em()->find(User::class, $target->getId());
        self::assertSame('Ada', $reloaded?->getFirstName());
        self::assertSame('https://example.test/picture.png', $reloaded?->getPictureUrl());
    }

    public function testRozierCreationGoesThroughTheService(): void
    {
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/users/add');
        self::assertResponseIsSuccessful();
        $username = 'rozier-'.uniqid();
        $this->client->submit($crawler->filter('form#add-user-form')->form([
            'add_user[email]' => $username.'@example.test',
            'add_user[username]' => $username,
        ]));

        self::assertResponseRedirects();
        $this->em()->clear();
        $user = $this->em()->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->created[] = [User::class, (int) $user->getId()];
        self::assertEmailCount(1);
        self::assertTrue($this->logs->hasInfoThatContains($username));
    }

    private function commandTester(string $name): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find($name));
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return list<string>
     */
    private function messages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage().json_encode($violation->getParameters());
        }

        return $messages;
    }

    private function uniqueEmail(): string
    {
        return 'user-manager-edit-'.uniqid().'@example.test';
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null, string $password = 'not-used'): User
    {
        $user = new User();
        $user->setUsername('user-manager-edit-'.bin2hex(random_bytes(5)));
        $user->setEmail($user->getUsername().'@example.test');
        if (self::PASSWORD === $password) {
            $user->setPlainPassword($password);
        } else {
            $user->setPassword($password);
        }
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $user->setChroot($chroot);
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

    private function actorFor(User $user): Actor
    {
        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function manager(): UserManager
    {
        return static::getContainer()->get(UserManager::class);
    }
}
