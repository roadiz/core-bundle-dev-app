<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\ApiTokenHandler;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRotator;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserTwoFactorChangedEvent;
use RZ\Roadiz\TwoFactorBundle\Security\Provider\TwoFactorUserProviderInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Personal tokens are revoked when the owner's credentials or account state change, whatever
 * the path writing the User entity (ApiTokenRevocationListener), and when two-factor
 * authentication is activated or disabled (UserTwoFactorChangedEvent).
 */
final class ApiTokenRevocationTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use Factories;

    private const string URI = '/api/admin/me/tokens';
    private const string PASSWORD = 'Old-password-2026!';
    private const string NEW_PASSWORD = 'New-password-2026!';

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @return iterable<string, array{\Closure(User, EntityManagerInterface): void}>
     */
    public static function revokingChangeProvider(): iterable
    {
        yield 'password' => [static fn (User $user) => $user->setPlainPassword(self::NEW_PASSWORD)];
        yield 'same password typed again' => [static fn (User $user) => $user->setPlainPassword(self::PASSWORD)];
        yield 'email' => [static fn (User $user) => $user->setEmail('changed_'.$user->getEmail())];
        yield 'disabled then enabled' => [static function (User $user, EntityManagerInterface $em): void {
            $user->setEnabled(false);
            $em->flush();
            $user->setEnabled(true);
        }];
        yield 'locked then unlocked' => [static function (User $user, EntityManagerInterface $em): void {
            $user->setLocked(true);
            $em->flush();
            $user->setLocked(false);
        }];
    }

    /**
     * @param \Closure(User, EntityManagerInterface): void $change
     *
     * @dataProvider revokingChangeProvider
     */
    public function testChangeRevokesEveryTokenOfTheUser(\Closure $change): void
    {
        $user = $this->createUser();
        $first = $this->issue($user);
        $second = $this->issue($user);
        $em = $this->em();

        $change($user, $em);
        $em->flush();

        $this->assertStatus($first, 401);
        $this->assertStatus($second, 401);
    }

    /**
     * @return iterable<string, array{\Closure(User): void}>
     */
    public static function nonRevokingChangeProvider(): iterable
    {
        yield 'empty password' => [static fn (User $user) => $user->setPlainPassword('')];
        yield 'other fields' => [static function (User $user): void {
            $user->setFirstName('First');
            $user->setLastLogin(new \DateTime());
        }];
        yield 'enabled unchanged' => [static fn (User $user) => $user->setEnabled(true)];
    }

    /**
     * @param \Closure(User): void $change
     *
     * @dataProvider nonRevokingChangeProvider
     */
    public function testChangeKeepsTokens(\Closure $change): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);

        $change($user);
        $this->em()->flush();

        $this->assertStatus($secret, 200);
    }

    public function testOtherUsersKeepTheirTokens(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);
        $other = $this->createUser();

        $other->setPlainPassword(self::NEW_PASSWORD);
        $this->em()->flush();

        $this->assertStatus($secret, 200);
    }

    public function testRolledBackChangeKeepsTokens(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);
        $em = $this->em();
        $connection = $em->getConnection();

        $connection->beginTransaction();
        $user->setEmail('rolled_back_'.$user->getEmail());
        $em->flush();
        self::assertNotNull($connection->fetchOne('SELECT revoked_at FROM api_tokens WHERE user_id = ?', [$user->getId()]));
        $connection->rollBack();

        $this->assertStatus($secret, 200);
    }

    /**
     * The bulk revocation does not refresh managed tokens: authentication must not trust them.
     */
    public function testManagedTokenRevokedInTheSameKernelIsRefused(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);
        self::assertNotNull($this->em()->getRepository(ApiToken::class)->findOneBy(['user' => $user]));

        $user->setPlainPassword(self::NEW_PASSWORD);
        $this->em()->flush();

        $this->expectException(BadCredentialsException::class);
        (new ApiTokenHandler(self::getContainer()->get(ApiTokenRepository::class), self::getContainer()->get(ApiTokenRotator::class)))->getUserBadgeFrom($secret);
    }

    public function testRozierPasswordChangeRevokesTokens(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);

        $browser = self::createClient()->getKernelBrowser();
        self::loginPersona($browser, Persona::SUPERADMIN);
        $crawler = $browser->request('GET', '/rz-admin/users/edit/'.$user->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="user"]')->form();
        $form['user[plainPassword][first]'] = self::NEW_PASSWORD;
        $form['user[plainPassword][second]'] = self::NEW_PASSWORD;
        $browser->submit($form);
        self::assertResponseRedirects();

        $this->assertStatus($secret, 401);
    }

    public function testPublicPasswordResetRevokesTokens(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);
        $confirmationToken = bin2hex(random_bytes(16));
        $user->setConfirmationToken($confirmationToken);
        $user->setPasswordRequestedAt(new \DateTime());
        $this->em()->flush();
        $this->assertStatus($secret, 200);

        self::createClient()->request('PUT', '/api/users/password_reset', ['json' => [
            'token' => $confirmationToken,
            'plainPassword' => self::NEW_PASSWORD,
        ]]);
        self::assertResponseIsSuccessful();

        $this->assertStatus($secret, 401);
    }

    public function testConsolePasswordCommandRevokesTokens(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:password'));
        $tester->execute(['username' => $user->getUsername(), '--plain-password' => self::NEW_PASSWORD], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $this->assertStatus($secret, 401);
    }

    public function testTwoFactorActivationRevokesTokens(): void
    {
        $user = $this->createUser();
        $provider = self::getContainer()->get(TwoFactorUserProviderInterface::class);
        $twoFactorUser = $provider->createForUser($user);
        $secret = $this->issue($user);

        $provider->activate($twoFactorUser);

        $this->assertStatus($secret, 401);
    }

    public function testTwoFactorDisablingRevokesTokens(): void
    {
        $user = $this->createUser();
        $provider = self::getContainer()->get(TwoFactorUserProviderInterface::class);
        $twoFactorUser = $provider->createForUser($user);
        $provider->activate($twoFactorUser);
        $secret = $this->issue($user);

        $provider->disable($twoFactorUser);

        $this->assertStatus($secret, 401);
    }

    public function testTwoFactorEventDoesNotFlushOtherChanges(): void
    {
        $user = $this->createUser();
        $secret = $this->issue($user);
        $other = $this->createUser();
        $other->setFirstName('Not flushed');

        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new UserTwoFactorChangedEvent($user, true));

        $connection = $this->em()->getConnection();
        self::assertNull($connection->fetchOne('SELECT firstName FROM users WHERE id = ?', [$other->getId()]));
        $this->assertStatus($secret, 401);
    }

    /**
     * @return iterable<string, array{Persona}>
     */
    public static function accountStatePersonaProvider(): iterable
    {
        foreach ([Persona::USER_DISABLED, Persona::USER_EXPIRED, Persona::CREDENTIALS_EXPIRED] as $persona) {
            yield $persona->value => [$persona];
        }
    }

    /**
     * Token issued before the account state changed without any revoking write (expiration
     * dates, SQL update): refused by the UserChecker.
     *
     * @dataProvider accountStatePersonaProvider
     */
    public function testTokenOfAccountStatePersonaGets401(Persona $persona): void
    {
        $secret = ApiTokenIssuer::SECRET_PREFIX.bin2hex(random_bytes(32));
        $em = $this->em();
        $em->persist(new ApiToken(
            self::persona($persona),
            'issued before',
            ApiTokenIssuer::hashSecret($secret),
            false,
            new \DateTimeImmutable('+1 day'),
            ApiTokenOrigin::CONSOLE,
        ));
        $em->flush();

        $this->assertStatus($secret, 401);
    }

    private function assertStatus(string $secret, int $status): void
    {
        self::createClient()->request('GET', self::URI, ['auth_bearer' => $secret]);

        self::assertResponseStatusCodeSame($status);
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('api_revocation_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword(self::PASSWORD);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function issue(User $user): string
    {
        return self::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'test', ApiTokenOrigin::CONSOLE)['secret'];
    }
}
