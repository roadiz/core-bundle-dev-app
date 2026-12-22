<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Monolog\Logger;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Logger\DoctrineHandler;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Validator\Validation;
use Themes\Rozier\Forms\UserType;

/**
 * Changing the email, username or password of its own account requires its current password, or a recent login when the
 * account has none.
 */
final class UserOwnCredentialsTest extends WebTestCase
{
    private const PASSWORD = 'Kv7#pQ2!mZx9Lw4$';
    private const NEW_PASSWORD = 'Rt5&hN8@cYb3Qe6!';

    private KernelBrowser $client;

    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        foreach ($this->created as $id) {
            $user = $this->em()->find(User::class, $id);
            if (null !== $user) {
                $this->em()->remove($user);
            }
        }
        $this->em()->flush();

        parent::tearDown();
    }

    /**
     * @testWith ["email", "%s@example.test"]
     *           ["username", "%s"]
     */
    public function testEmailAndUsernameRequireTheCurrentPassword(string $field, string $format): void
    {
        // Logs are saved in database, as by default.
        $this->client->disableReboot();
        $logger = self::getContainer()->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new DoctrineHandler(
            self::getContainer()->get('doctrine'),
            self::getContainer()->get('security.token_storage'),
            self::getContainer()->get('request_stack'),
            self::getContainer()->get(DocumentUrlGeneratorInterface::class),
        ));
        $user = $this->createUser(self::PASSWORD);
        $username = $user->getUsername();
        $this->client->loginUser($user, 'main');
        $value = sprintf($format, 'new-'.uniqid());

        foreach (['', 'wrong'] as $password) {
            $this->submit($user, ['user['.$field.']' => $value, 'user[currentPassword]' => $password]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
            // Logging the refusal must not save the refused value.
            self::assertSame($username, $this->stored($user, $field));
        }
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM log WHERE level = 300 AND entity_class = ? AND entity_id = ?',
            [User::class, $user->getId()]
        ));

        $this->submit($user, ['user['.$field.']' => $value, 'user[currentPassword]' => self::PASSWORD]);
        self::assertResponseRedirects();
        self::assertSame($value, $this->stored($user, $field));
    }

    public function testUnchangedCredentialsDoNotRequireTheCurrentPassword(): void
    {
        $user = $this->createUser(self::PASSWORD);
        $this->client->loginUser($user, 'main');

        $this->submit($user, []);

        self::assertResponseRedirects();
    }

    /**
     * A project form type may call the constructor without the checker: nothing more is asked.
     */
    public function testFormTypeWithoutCheckerIsUnchanged(): void
    {
        $user = $this->createUser(self::PASSWORD);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $formFactory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addType(new UserType(self::getContainer()->get(Security::class), self::getContainer()->get(NodeChrootResolver::class)))
            ->getFormFactory();
        self::assertFalse($formFactory->create(UserType::class, $user)->has('currentPassword'));
        self::assertTrue(self::getContainer()->get('form.factory')->create(UserType::class, $user)->has('currentPassword'));
    }

    public function testWrongCurrentPasswordsAreLimited(): void
    {
        $user = $this->createUser(self::PASSWORD);
        $this->client->loginUser($user, 'main');
        $change = ['user[plainPassword][first]' => self::NEW_PASSWORD, 'user[plainPassword][second]' => self::NEW_PASSWORD];

        // The right one resets the count.
        foreach ([4, 5] as $attempts) {
            for ($i = 0; $i < $attempts; ++$i) {
                $this->submit($user, [...$change, 'user[currentPassword]' => 'wrong']);
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
            }
            $hash = $this->stored($user, 'password');
            $this->submit($user, [...$change, 'user[currentPassword]' => 4 === $attempts ? self::PASSWORD : self::NEW_PASSWORD]);
            if (4 === $attempts) {
                self::assertResponseRedirects();
                self::assertTrue(password_verify(self::NEW_PASSWORD, $this->stored($user, 'password')));
                $user = $this->em()->find(User::class, $user->getId());
                self::assertInstanceOf(User::class, $user);
                $this->client->loginUser($user, 'main');
            }
        }

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form#edit-user-form .uk-alert-danger', 'Too many');
        self::assertSame($hash, $this->stored($user, 'password'));
    }

    /**
     * Accounts without password (single sign-on) cannot type it: they need a recent login in the current session, never
     * the one of who impersonates them.
     */
    public function testAccountWithoutPasswordNeedsARecentLogin(): void
    {
        $user = $this->createUser('');
        $superAdmin = $this->createUser(self::PASSWORD, ['ROLE_SUPERADMIN']);
        $email = 'new-'.uniqid().'@example.test';

        $this->loginAt($user, time() - 6 * 60);
        $this->submit($user, []);
        self::assertResponseRedirects();

        $impersonation = new SwitchUserToken($user, 'main', $user->getRoles(), new UsernamePasswordToken($superAdmin, 'main', $superAdmin->getRoles()));
        foreach ([[time() - 6 * 60, null], [time(), $impersonation]] as [$authenticatedAt, $token]) {
            $this->loginAt($user, $authenticatedAt, $token);
            $this->submit($user, ['user[email]' => $email]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form#edit-user-form .uk-alert-danger');
            self::assertSame($user->getEmail(), $this->stored($user, 'email'));
        }

        $this->loginAt($user, time());
        $this->submit($user, [
            'user[email]' => $email,
            'user[plainPassword][first]' => self::NEW_PASSWORD,
            'user[plainPassword][second]' => self::NEW_PASSWORD,
        ]);
        self::assertResponseRedirects();
        self::assertSame($email, $this->stored($user, 'email'));
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->stored($user, 'password')));
    }

    public function testLoginTimeIsWrittenInTheSession(): void
    {
        $user = $this->createUser(self::PASSWORD);

        $form = $this->client->request('GET', '/rz-admin/login')->filter('button[type=submit].uk-button-primary')->form([
            'username' => $user->getUsername(),
            'password' => self::PASSWORD,
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertEqualsWithDelta(time(), $this->client->getRequest()->getSession()->get('_roadiz.authenticated_at'), 5);
    }

    private function loginAt(User $user, int $authenticatedAt, ?TokenInterface $token = null): void
    {
        $this->client->loginUser($user, 'main');
        $session = self::getContainer()->get('session.factory')->createSession();
        $session->setId((string) $this->client->getCookieJar()->get($session->getName())?->getValue());
        $session->start();
        if (null !== $token) {
            $session->set('_security_main', serialize($token));
        }
        $session->set('_roadiz.authenticated_at', $authenticatedAt);
        $session->save();
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(User $user, array $values): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$user->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form#edit-user-form')->form($values));
    }

    private function stored(User $user, string $column): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT '.$column.' FROM users WHERE id = ?', [$user->getId()]);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $password, array $roles = []): User
    {
        $user = new User();
        $user->setUsername('own-credentials-'.uniqid().'@example.test');
        $user->setEmail($user->getUsername());
        if ('' !== $password) {
            $user->setPlainPassword($password);
        }
        $roleRepository = $this->em()->getRepository(Role::class);
        foreach (['ROLE_BACKEND_USER', ...$roles] as $role) {
            $user->addRoleEntity($roleRepository->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = (int) $user->getId();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
