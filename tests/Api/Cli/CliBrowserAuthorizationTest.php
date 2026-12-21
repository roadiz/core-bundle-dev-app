<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiAuthorizationCode;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Test\Factories;

/**
 * Browser login flow of a command-line client: consent page `/rz-admin/cli/authorize` (session of
 * the `main` firewall: back-office user, recent full login, not impersonated, CSRF, password typed
 * again, never cached nor framed, strict loopback redirection) and `POST /api/cli/token/exchange` (single-use code
 * bound to its PKCE challenge and redirect URI, rate limited).
 */
final class CliBrowserAuthorizationTest extends WebTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string AUTHORIZE = '/rz-admin/cli/authorize';
    private const string EXCHANGE = '/api/cli/token/exchange';
    // RFC 7636, appendix B.
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const string REDIRECT_URI = 'http://127.0.0.1:53682/callback';
    private const string INVALID_GRANT = 'Invalid, expired or already used authorization code.';

    /**
     * @param array<string, string|null> $override null removes the parameter
     *
     * @return array<string, string>
     */
    private static function parameters(array $override = []): array
    {
        return array_filter([
            'response_type' => 'code',
            'client_name' => 'laptop CLI',
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'xyz-state',
            ...$override,
        ], static fn (?string $value): bool => null !== $value);
    }

    /**
     * @param array<string, string|null> $override
     */
    private static function authorizeUrl(array $override = []): string
    {
        return self::AUTHORIZE.'?'.http_build_query(self::parameters($override));
    }

    /**
     * Consents on the authorization page and returns the code from the loopback redirection.
     *
     * @param array<string, string|null> $override
     */
    private static function consent(KernelBrowser $client, array $override = []): string
    {
        $crawler = $client->request('GET', self::authorizeUrl($override));
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));

        self::assertResponseStatusCodeSame(302);
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(($override['redirect_uri'] ?? self::REDIRECT_URI).'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame($override['state'] ?? 'xyz-state', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function exchange(KernelBrowser $client, string $code, string $verifier = self::VERIFIER, string $redirectUri = self::REDIRECT_URI, ?string $ip = null): array
    {
        $client->jsonRequest('POST', self::EXCHANGE, [
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
        ], ['REMOTE_ADDR' => $ip ?? self::randomIp()]);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function assertInvalidGrant(array $data): void
    {
        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertSame(self::INVALID_GRANT, $data['detail'] ?? null);
        self::assertArrayNotHasKey('token', $data);
    }

    private static function assertSecuredPage(): void
    {
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
    }

    private static function randomIp(): string
    {
        return '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
    }

    private static function codeCount(): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiAuthorizationCode::class)->count([]);
    }

    public function testFullFlowIssuesAWorkingToken(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));

        $crawler = $client->request('GET', self::authorizeUrl(['read_only' => '1', 'expires_in' => '7']));
        self::assertResponseIsSuccessful();
        self::assertSecuredPage();
        self::assertStringContainsString('laptop CLI', $crawler->filter('.content-cli-authorize')->text());
        self::assertStringContainsString('localhost', $crawler->filter('.content-cli-authorize')->text());
        self::assertStringContainsString('53682', $crawler->filter('.content-cli-authorize')->text());

        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseStatusCodeSame(302);
        self::assertSecuredPage();
        self::assertResponseHeaderSame('referrer-policy', 'no-referrer');
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $query['code']);

        $data = self::exchange($client, $query['code']);
        self::assertResponseStatusCodeSame(201);
        self::assertMatchesRegularExpression('/^rzp_[0-9a-f]{64}$/', $data['token']);
        self::assertSame('laptop CLI', $data['name']);
        self::assertTrue($data['readOnly']);
        self::assertTrue($data['administration']);
        self::assertSame(ApiTokenOrigin::BROWSER->value, $data['createdFrom']);
        self::assertEqualsWithDelta((new \DateTimeImmutable('+7 days'))->getTimestamp(), (new \DateTimeImmutable($data['expiresAt']))->getTimestamp(), 60);
        self::assertResponseNotHasCookie('PHPSESSID');

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), iterator_to_array($transport->getSent())),
            fn (object $message) => $message instanceof ApiTokenIssuedMessage,
        ));
        self::assertCount(1, $messages);
        self::assertSame($data['id'], $messages[0]->getTokenId());

        $token = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $data['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame(Persona::EDITOR->username(), $token->getUser()->getUsername());
        // Only the hash of the code is stored, and the code is gone.
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(ApiAuthorizationCode::class)->findOneBy(['codeHash' => ApiTokenIssuer::hashSecret($query['code'])]));

        $client->request('GET', '/api/admin/me/tokens', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$data['token']]);
        self::assertResponseIsSuccessful();
    }

    /**
     * The user may refuse administration with the consent checkbox; a client asking `administration=0` gets no
     * checkbox, so the user cannot grant it back.
     */
    public function testConsentWithoutAdministration(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::SUPERADMIN));

        $crawler = $client->request('GET', self::authorizeUrl());
        $form = $crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]);
        $form['administration']->tick();
        $client->submit($form);
        self::assertResponseStatusCodeSame(302);
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        $data = self::exchange($client, $query['code']);
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($data['administration']);

        $crawler = $client->request('GET', self::authorizeUrl(['administration' => '0']));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[type=checkbox][name=administration]'));
        self::assertCount(1, $crawler->filter('input[type=hidden][name=administration][value="0"]'));
        $data = self::exchange($client, self::consent($client, ['administration' => '0']));
        self::assertFalse($data['administration']);
        $token = self::getContainer()->get(EntityManagerInterface::class)->find(ApiToken::class, $data['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertFalse($token->hasAdministration());
    }

    public function testCodeIsSingleUse(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);

        self::exchange($client, $code);
        self::assertResponseStatusCodeSame(201);
        self::assertInvalidGrant(self::exchange($client, $code));
    }

    public function testExpiredCodeIsRejected(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'UPDATE api_authorization_codes SET expires_at = :past WHERE code_hash = :hash',
            ['past' => (new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s'), 'hash' => ApiTokenIssuer::hashSecret($code)],
        );

        self::assertInvalidGrant(self::exchange($client, $code));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_authorization_codes WHERE code_hash = ?', [ApiTokenIssuer::hashSecret($code)]));
    }

    public function testWrongVerifierBurnsTheCode(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);

        self::assertInvalidGrant(self::exchange($client, $code, str_repeat('a', 43)));
        self::assertInvalidGrant(self::exchange($client, $code));
    }

    public function testOtherRedirectUriIsRejected(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);

        self::assertInvalidGrant(self::exchange($client, $code, redirectUri: 'http://127.0.0.1:53683/callback'));
    }

    public function testIpv6LoopbackIsAllowed(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client, ['redirect_uri' => 'http://[::1]:53682/callback']);

        self::exchange($client, $code, redirectUri: 'http://[::1]:53682/callback');
        self::assertResponseStatusCodeSame(201);
    }

    public function testUnknownCodeAndMalformedBodyAreRejected(): void
    {
        $client = self::createClient();
        self::assertInvalidGrant(self::exchange($client, bin2hex(random_bytes(32))));

        $client->request('POST', self::EXCHANGE, server: ['REMOTE_ADDR' => self::randomIp()]);
        self::assertResponseStatusCodeSame(400);
        $client->jsonRequest('POST', self::EXCHANGE, ['code' => ['x'], 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT_URI], ['REMOTE_ADDR' => self::randomIp()]);
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', self::EXCHANGE);
        self::assertResponseStatusCodeSame(405);
    }

    public function testExchangeIsRateLimitedPerIp(): void
    {
        $client = self::createClient();
        $ip = self::randomIp();
        for ($i = 0; $i < 10; ++$i) {
            self::exchange($client, bin2hex(random_bytes(32)), ip: $ip);
            self::assertResponseStatusCodeSame(400);
        }

        self::exchange($client, bin2hex(random_bytes(32)), ip: $ip);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('retry-after');
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'https' => [['redirect_uri' => 'https://127.0.0.1:53682/callback']];
        yield 'localhost' => [['redirect_uri' => 'http://localhost:53682/callback']];
        yield 'other host' => [['redirect_uri' => 'http://192.168.1.10:53682/callback']];
        yield 'suffixed host' => [['redirect_uri' => 'http://127.0.0.1.attacker.test:53682/callback']];
        yield 'user info' => [['redirect_uri' => 'http://attacker.test@127.0.0.1:53682/callback']];
        yield 'other path' => [['redirect_uri' => 'http://127.0.0.1:53682/other']];
        yield 'query' => [['redirect_uri' => 'http://127.0.0.1:53682/callback?next=https://attacker.test']];
        yield 'fragment' => [['redirect_uri' => 'http://127.0.0.1:53682/callback#x']];
        yield 'trailing new line' => [['redirect_uri' => "http://127.0.0.1:53682/callback\n"]];
        yield 'no port' => [['redirect_uri' => 'http://127.0.0.1/callback']];
        yield 'privileged port' => [['redirect_uri' => 'http://127.0.0.1:80/callback']];
        yield 'port out of range' => [['redirect_uri' => 'http://127.0.0.1:70000/callback']];
        yield 'no redirect_uri' => [['redirect_uri' => null]];
        yield 'plain method' => [['code_challenge_method' => 'plain']];
        yield 'no method' => [['code_challenge_method' => null]];
        yield 'no challenge' => [['code_challenge' => null]];
        yield 'short challenge' => [['code_challenge' => 'abc']];
        yield 'implicit flow' => [['response_type' => 'token']];
        yield 'no state' => [['state' => null]];
        yield 'invalid read_only' => [['read_only' => 'yes']];
        yield 'zero lifetime' => [['expires_in' => '0']];
        yield 'lifetime above maximum' => [['expires_in' => '91']];
        yield 'control character in client name' => [['client_name' => "cli\u{202E}"]];
    }

    /**
     * @param array<string, string|null> $override
     *
     * @dataProvider invalidRequestProvider
     */
    public function testInvalidRequestNeverRedirects(array $override): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));

        $crawler = $client->request('GET', self::authorizeUrl($override));

        self::assertResponseStatusCodeSame(400);
        self::assertSecuredPage();
        self::assertFalse($client->getResponse()->headers->has('Location'));
        self::assertCount(0, $crawler->filter('button[name=decision]'));
    }

    public function testDenyRedirectsWithAccessDenied(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $before = self::codeCount();

        $crawler = $client->request('GET', self::authorizeUrl());
        $client->submit($crawler->filter('button[name=decision][value=deny]')->form());

        self::assertResponseRedirects(self::REDIRECT_URI.'?error=access_denied&state=xyz-state');
        self::assertSame($before, self::codeCount());
    }

    public function testConsentRequiresTheCsrfToken(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $before = self::codeCount();

        $client->request('POST', self::AUTHORIZE, [...self::parameters(), 'decision' => 'allow']);
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($client->getResponse()->headers->has('Location'));
        $client->request('POST', self::AUTHORIZE, [...self::parameters(), 'decision' => 'allow', '_token' => 'forged']);
        self::assertResponseStatusCodeSame(400);

        self::assertSame($before, self::codeCount());
    }

    /**
     * Same confirmation as `/rz-admin/cli/tokens`: a session alone never turns into a token.
     */
    public function testConsentRequiresThePassword(): void
    {
        $client = self::createClient();
        self::loginRecently($client, $this->createUser());
        $before = self::codeCount();

        $crawler = $client->request('GET', self::authorizeUrl());
        self::assertCount(1, $crawler->filter('.content-cli-authorize input[name=password]'));
        foreach (['', 'wrong-password'] as $password) {
            $crawler = $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => $password]));
            self::assertResponseStatusCodeSame(403);
            self::assertSecuredPage();
            self::assertFalse($client->getResponse()->headers->has('Location'));
            self::assertNotSame('', trim($crawler->filter('.content-cli-authorize .uk-alert-danger')->text('')));
        }
        self::assertSame($before, self::codeCount());

        // The page is shown again: the right password goes through.
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseStatusCodeSame(302);
        self::assertStringStartsWith(self::REDIRECT_URI.'?code=', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testConsentPasswordIsRateLimited(): void
    {
        $client = self::createClient();
        self::loginRecently($client, $this->createUser());
        $before = self::codeCount();

        $crawler = $client->request('GET', self::authorizeUrl());
        for ($i = 0; $i < 5; ++$i) {
            $crawler = $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => 'wrong-password']));
            self::assertResponseStatusCodeSame(403);
        }

        // Even the right password, once the limit is reached.
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseStatusCodeSame(429);
        self::assertSame($before, self::codeCount());
    }

    public function testAccountWithoutPasswordNeedsAVeryRecentLogin(): void
    {
        $client = self::createClient();
        $user = $this->createUser(withPassword: false);
        $before = self::codeCount();

        // Less than 15 minutes: the page opens, but more than 5 minutes: no code.
        self::loginRecently($client, $user, time() - 6 * 60);
        $crawler = $client->request('GET', self::authorizeUrl());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name=password]'));
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form());
        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, self::codeCount());

        self::loginRecently($client, $user);
        $crawler = $client->request('GET', self::authorizeUrl());
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form());
        self::assertResponseStatusCodeSame(302);
        self::assertSame($before + 1, self::codeCount());
    }

    public function testRememberMeSessionMustLogInAgain(): void
    {
        $client = self::createClient();
        $editor = self::persona(Persona::EDITOR);
        self::loginRecently($client, $editor, token: new RememberMeToken($editor, 'main'));

        $crawler = $client->request('GET', self::authorizeUrl());

        self::assertResponseIsSuccessful();
        self::assertSecuredPage();
        self::assertCount(0, $crawler->filter('button[name=decision]'));
        self::assertCount(1, $crawler->filter('.content-cli-reauthenticate form'));

        // Logged out, then back to the page, which the entry point sends to the login form.
        $client->submit($crawler->filter('.content-cli-reauthenticate form')->form());
        self::assertResponseRedirects();
        self::assertStringStartsWith(self::AUTHORIZE.'?', (string) $client->getResponse()->headers->get('Location'));
        $client->followRedirect();
        self::assertResponseRedirects('/rz-admin/login');
    }

    public function testStaleSessionMustLogInAgain(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR), time() - 15 * 60);

        $crawler = $client->request('GET', self::authorizeUrl());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('button[name=decision]'));
        self::assertCount(1, $crawler->filter('.content-cli-reauthenticate form'));

        // Consent posted from a page left open: refused too.
        $before = self::codeCount();
        $client->request('POST', self::AUTHORIZE, [...self::parameters(), 'decision' => 'allow']);
        self::assertResponseIsSuccessful();
        self::assertSame($before, self::codeCount());

        // A GET never logs out: the session is still there.
        $client->request('GET', '/rz-admin/cli/tokens');
        self::assertResponseIsSuccessful();
    }

    public function testReauthenticationRequiresTheCsrfTokenAndStaysOnTheCliPages(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR), time() - 3600);

        $client->request('POST', '/rz-admin/cli/reauthenticate', ['target' => self::authorizeUrl()]);
        self::assertResponseStatusCodeSame(400);

        $crawler = $client->request('GET', self::authorizeUrl());
        $client->submit($crawler->filter('.content-cli-reauthenticate form')->form(['target' => 'https://attacker.test/rz-admin/cli/tokens']));
        self::assertResponseRedirects('/rz-admin/cli/tokens');
    }

    public function testLoginWithTwoFactorAuthenticationIsRecentOnceComplete(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/rz-admin/login');
        $form = $crawler->filter('#login-form button[type=submit]')->form([
            'username' => Persona::USER_2FA->username(),
            'password' => PersonaStory::TEST_PASSWORD,
        ]);
        $form['_remember_me']->untick();
        $client->submit($form, [], ['REMOTE_ADDR' => self::randomIp()]);

        // Password checked, second factor pending: no access yet.
        $client->request('GET', self::authorizeUrl());
        self::assertResponseRedirects();
        self::assertStringContainsString('/2fa', (string) $client->getResponse()->headers->get('Location'));

        $crawler = $client->followRedirect();
        $client->submit($crawler->filter('form')->form(['_auth_code' => self::personaTotpCode()]));
        // Back to the authorization page (target path), now granted.
        self::assertResponseRedirects();
        $crawler = $client->request('GET', self::authorizeUrl());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('button[name=decision][value=allow]'));
    }

    public function testImpersonatedSessionIsRefused(): void
    {
        $client = self::createClient();
        $editor = self::persona(Persona::EDITOR);
        $superadmin = self::persona(Persona::SUPERADMIN);
        $original = new UsernamePasswordToken($superadmin, 'main', $superadmin->getRoles());
        self::loginRecently($client, $editor, token: new SwitchUserToken($editor, 'main', $editor->getRoles(), $original));

        $client->request('GET', self::authorizeUrl());
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', self::AUTHORIZE, [...self::parameters(), 'decision' => 'allow']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/rz-admin/cli/tokens');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicUserIsRefused(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::PUBLIC_USER));
        $client->request('GET', self::authorizeUrl());
        self::assertResponseStatusCodeSame(403);
    }

    public function testOpenIdAccountWithoutUserEntityIsRefused(): void
    {
        // Back-office role, but no local User entity.
        $client = self::createClient();
        self::loginRecently($client, self::openIdAccount());
        $client->request('GET', self::authorizeUrl());
        self::assertResponseStatusCodeSame(403);
    }

    public function testBearerTokenWithoutSessionIsSentToTheLoginForm(): void
    {
        $client = self::createClient();
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];

        $client->request('GET', self::authorizeUrl(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);

        self::assertResponseRedirects('/rz-admin/login');
    }

    public function testDisabledAccountBetweenConsentAndExchangeGetsNoToken(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);
        $code = self::consent($client);

        $em = self::updateUser($user, static fn (User $user) => $user->setEnabled(false));

        self::assertInvalidGrant(self::exchange($client, $code));
    }

    public function testRoleRemovedBetweenConsentAndExchangeGetsNoToken(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);
        $code = self::consent($client);

        // Not a credential change: the code survives, the issuer refuses.
        $em = self::updateUser($user, static fn (User $user) => $user->setUserRoles([]));
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM api_authorization_codes WHERE code_hash = ?', [ApiTokenIssuer::hashSecret($code)]));

        self::assertInvalidGrant(self::exchange($client, $code));
    }

    public function testPasswordChangeDeletesPendingCodes(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        self::loginRecently($client, $user);
        $code = self::consent($client);

        $em = self::updateUser($user, static fn (User $user) => $user->setPlainPassword('Another-Strong-Password-43!'));

        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM api_authorization_codes WHERE code_hash = ?', [ApiTokenIssuer::hashSecret($code)]));
        self::assertInvalidGrant(self::exchange($client, $code));
    }

    /**
     * Changes the user outside of any request (no session, no logged-in token).
     *
     * @param callable(User): mixed $change
     */
    private static function updateUser(User $user, callable $change): EntityManagerInterface
    {
        self::getContainer()->get('security.token_storage')->setToken(null);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        $change($user);
        $em->flush();

        return $em;
    }

    private function createUser(bool $withPassword = true): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('cli_browser_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        if ($withPassword) {
            $user->setPlainPassword(PersonaStory::TEST_PASSWORD);
        }
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
