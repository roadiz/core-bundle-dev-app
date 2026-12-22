<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use ApiPlatform\Symfony\Bundle\Test\Response;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Message\Handler\ApiTokenIssuedMessageHandler;
use RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/cli/token` (json_login of the `api_cli` firewall): personal token issued for a
 * password (+ TOTP code), back-office users only, throttled, uniform failures, never cached,
 * never logged, owner notified by email.
 */
final class CliTokenTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;
    use MailerAssertionsTrait;

    private const string URI = '/api/cli/token';
    private const string INVALID_CREDENTIALS = 'Invalid credentials.';

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    private static function login(array $body, array $options = [], ?Client $client = null): Response
    {
        $response = ($client ?? self::createClient())->request('POST', self::URI, [
            'json' => $body,
            // Fresh IP: the per-IP login throttling must not leak between tests.
            'headers' => ['REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)],
            ...$options,
        ]);
        \assert($response instanceof Response);

        return $response;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function credentials(Persona $persona, array $extra = []): array
    {
        return ['username' => $persona->username(), 'password' => PersonaStory::TEST_PASSWORD, ...$extra];
    }

    private static function tokenCount(?User $user = null): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiToken::class)->count(null !== $user ? ['user' => $user] : []);
    }

    /**
     * @return list<ApiTokenIssuedMessage>
     */
    private static function issuedMessages(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), iterator_to_array($transport->getSent())),
            fn (object $message) => $message instanceof ApiTokenIssuedMessage,
        ));
    }

    private static function assertNoStore(): void
    {
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    /**
     * @return iterable<string, array{Persona}>
     */
    public static function backendPersonaProvider(): iterable
    {
        foreach ([Persona::BACKEND_MINIMAL, Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN, Persona::SUPERADMIN] as $persona) {
            yield $persona->value => [$persona];
        }
    }

    /**
     * @dataProvider backendPersonaProvider
     */
    public function testBackendPersonaGetsAWorkingToken(Persona $persona): void
    {
        $response = self::login(self::credentials($persona, ['name' => 'laptop']));

        self::assertResponseStatusCodeSame(201);
        self::assertNoStore();
        $data = $response->toArray();
        self::assertMatchesRegularExpression('/^rzp_[0-9a-f]{64}$/', $data['token']);
        self::assertSame('laptop', $data['name']);
        self::assertFalse($data['readOnly']);
        self::assertTrue($data['administration']);
        self::assertSame(ApiTokenOrigin::PASSWORD->value, $data['createdFrom']);
        self::assertResponseNotHasCookie('PHPSESSID');

        $token = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $data['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame($persona->username(), $token->getUser()->getUsername());
        self::assertEqualsWithDelta((new \DateTimeImmutable('+30 days'))->getTimestamp(), $token->getExpiresAt()->getTimestamp(), 60);

        self::createClient()->request('GET', '/api/admin/me/tokens', ['auth_bearer' => $data['token']]);
        self::assertResponseIsSuccessful();
    }

    public function testReadOnlyAndBoundedLifetime(): void
    {
        $data = self::login(self::credentials(Persona::EDITOR, ['readOnly' => true, 'expiresIn' => 7]))->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($data['readOnly']);
        self::assertEqualsWithDelta((new \DateTimeImmutable('+7 days'))->getTimestamp(), (new \DateTimeImmutable($data['expiresAt']))->getTimestamp(), 60);
        $token = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $data['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertTrue($token->isReadOnly());
        self::assertSame(CliTokenSuccessHandler::DEFAULT_NAME, $token->getName());
    }

    public function testWithoutAdministration(): void
    {
        $data = self::login(self::credentials(Persona::SUPERADMIN, ['administration' => false]))->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertFalse($data['administration']);
        $token = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $data['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertFalse($token->hasAdministration());

        $me = self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => $data['token']])->toArray();
        self::assertFalse($me['token']['administration']);
        self::assertNotContains('ROLE_SUPERADMIN', $me['roles']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidOptionProvider(): iterable
    {
        yield 'lifetime above maximum' => [['expiresIn' => 91]];
        yield 'zero lifetime' => [['expiresIn' => 0]];
        yield 'lifetime as string' => [['expiresIn' => '7']];
        yield 'readOnly as string' => [['readOnly' => 'yes']];
        yield 'administration as string' => [['administration' => 'false']];
        yield 'administration as integer' => [['administration' => 0]];
        yield 'empty name' => [['name' => ' ']];
        yield 'name too long' => [['name' => str_repeat('a', 256)]];
        yield 'name as array' => [['name' => ['a']]];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @dataProvider invalidOptionProvider
     */
    public function testInvalidOptionsIssueNoToken(array $options): void
    {
        $count = self::tokenCount();

        $response = self::login(self::credentials(Persona::EDITOR, $options));

        self::assertResponseStatusCodeSame(400);
        self::assertNoStore();
        self::assertArrayNotHasKey('token', $response->toArray(false));
        self::assertSame($count, self::tokenCount());
    }

    public function testPublicUserNeverGetsAToken(): void
    {
        $user = self::persona(Persona::PUBLIC_USER);
        $count = self::tokenCount($user);

        $response = self::login(self::credentials(Persona::PUBLIC_USER));

        self::assertResponseStatusCodeSame(403);
        self::assertNoStore();
        self::assertArrayNotHasKey('token', $response->toArray(false));
        self::assertSame($count, self::tokenCount($user));
        self::assertSame([], self::issuedMessages());
    }

    public function testTwoFactorCodeIsRequired(): void
    {
        $user = self::persona(Persona::USER_2FA);
        $count = self::tokenCount($user);

        $response = self::login(self::credentials(Persona::USER_2FA));
        self::assertResponseStatusCodeSame(401);
        self::assertSame(self::unauthorizedProblem('Two-factor authentication code required.'), $response->toArray(false));

        self::login(self::credentials(Persona::USER_2FA, ['_auth_code' => '000000']));
        self::assertResponseStatusCodeSame(401);
        self::assertSame($count, self::tokenCount($user));

        $data = self::login(self::credentials(Persona::USER_2FA, ['_auth_code' => self::personaTotpCode()]))->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertNoStore();
        self::assertStringStartsWith('rzp_', $data['token']);
        self::assertSame($count + 1, self::tokenCount($user));
    }

    public function testWrongTwoFactorCodeIsNotCheckedBeforeThePassword(): void
    {
        $response = self::login(['username' => Persona::USER_2FA->username(), 'password' => 'wrong', '_auth_code' => '000000']);

        self::assertResponseStatusCodeSame(401);
        self::assertSame(self::unauthorizedProblem(self::INVALID_CREDENTIALS), $response->toArray(false));
    }

    /**
     * Unknown, disabled or locked accounts get the same answer as a wrong password, with or
     * without 2FA: no account enumeration, no confirmation of the password.
     */
    public function testFailuresDoNotRevealAccounts(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $disabled = $this->createUser('disabled', fn (User $user) => $user->setEnabled(false));
        $locked = $this->createUser('locked', fn (User $user) => $user->setLocked(true));
        $disabled2fa = $this->createUser('disabled_2fa', fn (User $user) => $user->setEnabled(false));
        $em->flush();
        $twoFactorUser = new TwoFactorUser();
        $twoFactorUser->setUser($disabled2fa);
        $twoFactorUser->setSecret('JBSWY3DPEHPK3PXP');
        $twoFactorUser->setActivatedAt(new \DateTime());
        $em->persist($twoFactorUser);
        $em->flush();
        $count = self::tokenCount();

        foreach ([
            'wrong password' => ['username' => Persona::EDITOR->username(), 'password' => 'wrong'],
            'unknown user' => ['username' => 'persona_does_not_exist', 'password' => 'wrong'],
            'disabled, wrong password' => ['username' => $disabled->getUsername(), 'password' => 'wrong'],
            'disabled, right password' => ['username' => $disabled->getUsername(), 'password' => PersonaStory::TEST_PASSWORD],
            'locked, right password' => ['username' => $locked->getUsername(), 'password' => PersonaStory::TEST_PASSWORD],
            'disabled with 2FA, right password' => ['username' => $disabled2fa->getUsername(), 'password' => PersonaStory::TEST_PASSWORD],
            'disabled with 2FA, right password and a code' => ['username' => $disabled2fa->getUsername(), 'password' => PersonaStory::TEST_PASSWORD, '_auth_code' => '000000'],
            'empty password' => ['username' => Persona::EDITOR->username(), 'password' => ''],
        ] as $case => $body) {
            $response = self::login($body);
            self::assertSame(401, $response->getStatusCode(), $case);
            self::assertSame(self::unauthorizedProblem(self::INVALID_CREDENTIALS), $response->toArray(false), $case);
            self::assertSame('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? null, $case);
            self::assertNoStore();
        }
        self::assertSame($count, self::tokenCount());
    }

    /**
     * An account without password (single sign-on) fails like any other one, for the same cost: the failure listener,
     * which adds the missing password hash, is called by the firewall.
     */
    public function testAccountWithoutPasswordFailsLikeAnyOther(): void
    {
        $user = $this->createUser('sso', fn (User $user) => $user->setPlainPassword(null)->setPassword(''));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        foreach (['', PersonaStory::TEST_PASSWORD] as $password) {
            $response = self::login(['username' => $user->getUsername(), 'password' => $password]);
            self::assertSame(401, $response->getStatusCode());
            self::assertSame(self::unauthorizedProblem(self::INVALID_CREDENTIALS), $response->toArray(false));
        }

        $listeners = array_filter(
            self::getContainer()->get('security.event_dispatcher.api_cli')->getListeners(LoginFailureEvent::class),
            fn (mixed $listener) => \is_array($listener) && $listener[0] instanceof CliLoginFailureHandler,
        );
        self::assertCount(1, $listeners);
    }

    public function testLoginIsThrottled(): void
    {
        $user = $this->createUser('throttled');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client = self::createClient();
        $options = ['headers' => ['REMOTE_ADDR' => '10.255.'.random_int(0, 255).'.'.random_int(1, 254)]];

        for ($i = 0; $i < 3; ++$i) {
            self::login(['username' => $user->getUsername(), 'password' => 'wrong'], $options, $client);
            self::assertResponseStatusCodeSame(401);
        }
        $response = self::login(['username' => $user->getUsername(), 'password' => PersonaStory::TEST_PASSWORD], $options, $client);

        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('Too many failed login attempts', $response->toArray(false)['detail']);
        self::assertSame(0, self::tokenCount($user));
    }

    /**
     * A token is never issued from another credential: personal token, JWT or back-office session.
     */
    public function testNoTokenFromAnotherCredential(): void
    {
        $count = self::tokenCount();
        foreach ([
            'personal token' => self::personaApiToken(Persona::EDITOR)['secret'],
            'JWT' => self::credential(CredentialPersona::FULL_JWT),
        ] as $case => $bearer) {
            $response = self::login(['username' => Persona::EDITOR->username(), 'password' => ''], ['auth_bearer' => $bearer]);
            self::assertSame(401, $response->getStatusCode(), $case);
        }
        ++$count; // personaApiToken() above

        $client = self::createClient();
        self::loginPersona($client, Persona::EDITOR);
        $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        self::login(['username' => Persona::EDITOR->username(), 'password' => ''], [], $client);
        self::assertResponseStatusCodeSame(401);

        self::assertSame($count, self::tokenCount());
    }

    public function testNonJsonRequestIsRejected(): void
    {
        $response = self::createClient()->request('POST', self::URI, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => 'username='.Persona::EDITOR->username().'&password='.PersonaStory::TEST_PASSWORD,
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertNoStore();
        self::assertArrayNotHasKey('token', $response->toArray(false));
    }

    public function testOnlyPost(): void
    {
        self::createClient()->request('GET', self::URI);

        self::assertResponseStatusCodeSame(405);
    }

    public function testNeitherSecretNorPasswordIsLogged(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $data = self::login(self::credentials(Persona::EDITOR), [], $client)->toArray();
        self::assertResponseStatusCodeSame(201);
        self::login(['username' => Persona::EDITOR->username(), 'password' => 'wrong-secret-password'], [], $client);

        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertNotEmpty($handler->getRecords());
        $formatter = new LineFormatter(null, null, true, true, true);
        $logs = implode("\n", array_map(fn ($record) => $formatter->format($record), $handler->getRecords()));
        self::assertStringNotContainsString($data['token'], $logs);
        self::assertStringNotContainsString(substr($data['token'], 4), $logs);
        self::assertStringNotContainsString(PersonaStory::TEST_PASSWORD, $logs);
        self::assertStringNotContainsString('wrong-secret-password', $logs);
    }

    public function testOwnerIsNotifiedByEmailWithoutTheSecret(): void
    {
        $data = self::login(self::credentials(Persona::EDITOR, ['name' => '<a href="https://example.test">x</a>', 'administration' => false]))->toArray();
        self::assertResponseStatusCodeSame(201);

        $messages = self::issuedMessages();
        self::assertCount(1, $messages);
        self::assertSame($data['id'], $messages[0]->getTokenId());

        self::getContainer()->get(ApiTokenIssuedMessageHandler::class)($messages[0]);

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', Persona::EDITOR->username().'@example.test');
        self::assertSame('A personal API token was created for your account', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('&lt;a href="https://example.test"&gt;x&lt;/a&gt;', $html);
        self::assertStringNotContainsString('<a href="https://example.test">', $html);
        self::assertStringContainsString('Password login (CLI)', $html);
        foreach ([$html, (string) $email->getTextBody()] as $body) {
            self::assertStringNotContainsString($data['token'], $body);
            self::assertStringContainsString('Read and write, without administration', $body);
        }
    }

    /**
     * @param (callable(User): mixed)|null $configure
     */
    private function createUser(string $suffix, ?callable $configure = null): User
    {
        $user = new User();
        $user->setUsername('cli_'.$suffix.'_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword(PersonaStory::TEST_PASSWORD);
        if (null !== $configure) {
            $configure($user);
        }
        self::getContainer()->get(EntityManagerInterface::class)->persist($user);

        return $user;
    }

    /**
     * Problem document of a CLI login error (application/problem+json).
     *
     * @return array<string, int|string>
     */
    private static function unauthorizedProblem(string $detail): array
    {
        return ['type' => '/errors/401', 'title' => 'Unauthorized', 'status' => 401, 'detail' => $detail];
    }
}
