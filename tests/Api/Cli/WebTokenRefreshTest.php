<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Controller\CliTokenRefreshController;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\ApiBundle\Token\RefreshCookie;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/cli/token/refresh`: a browser application of the same site (`web_cookie_redirect_uris`) renews its token
 * with a refresh token its scripts never see.
 */
final class WebTokenRefreshTest extends WebTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use Factories;

    private const string REFRESH = '/api/cli/token/refresh';
    private const string EXCHANGE = '/api/cli/token/exchange';
    private const string ROTATE = '/api/cli/token/rotate';
    private const string TOKENS = '/api/admin/me/tokens';
    private const string ORIGIN = 'https://same-site.example.test';
    private const string REDIRECT_URI = self::ORIGIN.'/auth/callback';
    private const string BEARER_ORIGIN = 'https://admin.example.test';
    // RFC 7636, appendix B.
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private KernelBrowser $client;
    private User $user;
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->maxLogId = (int) self::connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
        $this->user = new User();
        $this->user->setUsername('web_refresh_'.bin2hex(random_bytes(4)));
        $this->user->setEmail($this->user->getUsername().'@example.test');
        $this->user->setUserRoles(['ROLE_BACKEND_USER']);
        $this->user->setPlainPassword('Old-password-2026!');
        self::em()->persist($this->user);
        self::em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::connection()->executeStatement('DELETE FROM users WHERE id = ?', [$this->user->getId()]);
        self::connection()->executeStatement("DELETE FROM api_tokens WHERE created_from = 'web'");
        self::connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        parent::tearDown();
    }

    public function testExchangeSetsTheCookieAndNeverShowsTheRefreshToken(): void
    {
        $code = $this->consent();
        $data = $this->exchange($code);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
        self::assertResponseHeaderSame('access-control-allow-credentials', 'true');
        self::assertSame(['token', 'id', 'name', 'readOnly', 'administration', 'createdFrom', 'expiresAt', 'sessionExpiresAt'], array_keys($data));
        self::assertEqualsWithDelta(time() + 15 * 60, strtotime($data['expiresAt']), 60);
        self::assertEqualsWithDelta(time() + 24 * 3600, strtotime($data['sessionExpiresAt']), 60);

        $cookie = $this->responseCookie();
        self::assertNotNull($cookie);
        self::assertStringStartsWith('__Secure-roadiz_refresh_', $cookie->getName());
        self::assertMatchesRegularExpression('/^rzr_[0-9a-f]{64}$/', (string) $cookie->getValue());
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        self::assertSame(self::REFRESH, $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertSame(strtotime($data['sessionExpiresAt']), $cookie->getExpiresTime());
        self::assertStringNotContainsString((string) $cookie->getValue(), (string) $this->client->getResponse()->getContent());

        // The browser sends it back: the whole flow works.
        $refreshed = $this->refresh((string) $cookie->getValue());
        self::assertResponseStatusCodeSame(201);
        self::assertSame($data['sessionExpiresAt'], $refreshed['sessionExpiresAt']);
    }

    /**
     * A form of another site must not leave the cookie of its own session in the browser of the user.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function untrustedOriginProvider(): iterable
    {
        yield 'no origin' => [[]];
        yield 'other site' => [['HTTP_ORIGIN' => 'https://evil.example.test']];
        yield 'opaque origin' => [['HTTP_ORIGIN' => 'null']];
        yield 'application without cookie' => [['HTTP_ORIGIN' => self::BEARER_ORIGIN]];
        yield 'cross-site application' => [['HTTP_ORIGIN' => self::ORIGIN, 'HTTP_SEC_FETCH_SITE' => 'cross-site']];
    }

    /**
     * @dataProvider untrustedOriginProvider
     *
     * @param array<string, string> $server
     */
    public function testUntrustedOriginIsRefused(array $server): void
    {
        ['refreshSecret' => $refresh] = $this->issue();
        $data = $this->refresh($refresh, $server);
        self::assertResponseStatusCodeSame(403);
        self::assertArrayNotHasKey('token', $data);
        self::assertNull($this->responseCookie());
        self::assertNull($this->row($refresh)['rotated_at']);

        $this->client->jsonRequest('POST', self::EXCHANGE, ['code' => 'x', 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT_URI], ['REMOTE_ADDR' => self::ip(), ...$server]);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('its own origin', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->responseCookie());
    }

    public function testRefreshReplacesBothTokens(): void
    {
        ['secret' => $old, 'refreshSecret' => $oldRefresh] = $this->issue(readOnly: true, administration: false);

        $data = $this->refresh($oldRefresh);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
        self::assertResponseHeaderSame('access-control-allow-credentials', 'true');
        self::assertSame([true, false, 'web'], [$data['readOnly'], $data['administration'], $data['createdFrom']]);
        $newRefresh = (string) $this->responseCookie()?->getValue();
        self::assertStringStartsWith('rzr_', $newRefresh);
        self::assertNotSame($oldRefresh, $newRefresh);
        self::assertNotSame($old, $data['token']);
        self::assertStringNotContainsString($newRefresh, (string) $this->client->getResponse()->getContent());
        self::assertSame($this->row($oldRefresh)['session_expires_at'], $this->row($newRefresh)['session_expires_at']);
        self::assertSame($this->row($oldRefresh)['family'], $this->row($newRefresh)['family']);

        // Another tab keeps its access token until it expires, even after the grace period.
        $this->update($oldRefresh, ['rotated_at' => '-10 minutes']);
        $this->assertStatus($old, 200);
        $this->assertStatus($data['token'], 200);
        self::assertNull($this->row($newRefresh)['revoked_at']);
    }

    public function testExpiredAccessTokenIsRefreshed(): void
    {
        ['secret' => $secret, 'refreshSecret' => $refresh] = $this->issue();
        $this->update($refresh, ['expires_at' => '-3 hours']);
        $this->assertStatus($secret, 401);
        // The session is still open: listed, hence revocable, and never purged.
        $repository = self::getContainer()->get(ApiTokenRepository::class);
        self::assertCount(1, $repository->findActiveByUser($this->user));
        $this->client->loginUser($this->owner(), 'main');
        $row = $this->client->request('GET', '/rz-admin/api/tokens')->filter('.content-api-tokens tbody tr');
        self::assertCount(1, $row);
        self::assertStringContainsString((new \DateTimeImmutable('+24 hours'))->format('Y-m-d'), $row->text());
        $repository->deleteInactiveSince(new \DateTimeImmutable('-1 hour'));

        $data = $this->refresh($refresh);
        self::assertResponseStatusCodeSame(201);
        $this->assertStatus($data['token'], 200);
    }

    public function testSessionEndIsNeverMoved(): void
    {
        $end = new \DateTimeImmutable('+10 minutes');
        ['refreshSecret' => $refresh] = $this->issue(sessionExpiresAt: $end);
        $data = $this->refresh($refresh);
        self::assertSame([$end->format(\DATE_ATOM), $end->format(\DATE_ATOM)], [$data['expiresAt'], $data['sessionExpiresAt']]);

        $refresh = (string) $this->responseCookie()?->getValue();
        $this->update($refresh, ['session_expires_at' => '-1 second']);
        $this->assertCannotRefresh($refresh);
    }

    /**
     * Lost response, or tabs sharing the cookie: always the most recent tokens of the session.
     */
    public function testRefreshingAgainDuringTheGracePeriodGivesTheCurrentTokens(): void
    {
        ['refreshSecret' => $first] = $this->issue();
        $second = $this->refresh($first)['token'];
        $secondRefresh = (string) $this->responseCookie()?->getValue();
        self::assertSame($second, $this->refresh($first)['token']);
        self::assertSame($secondRefresh, $this->responseCookie()?->getValue());

        $third = $this->refresh($secondRefresh)['token'];
        $thirdRefresh = (string) $this->responseCookie()?->getValue();
        self::assertSame($third, $this->refresh($first)['token']);
        self::assertSame($thirdRefresh, $this->responseCookie()?->getValue());
        self::assertSame(1, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_tokens WHERE family = ? AND rotated_at IS NULL', [$this->row($first)['family']]));
    }

    public function testReplayAfterTheGracePeriodRevokesTheSession(): void
    {
        ['refreshSecret' => $stolen] = $this->issue();
        $data = $this->refresh($stolen);
        $current = (string) $this->responseCookie()?->getValue();
        $this->update($stolen, ['rotated_at' => '-31 seconds']);

        $this->assertCannotRefresh($stolen);
        $this->assertCannotRefresh($current);
        $this->assertStatus($data['token'], 401);
    }

    /**
     * A stolen access token never outlives its 15 minutes, a refresh token is worth nothing elsewhere.
     */
    public function testEachTokenHasOneUse(): void
    {
        ['secret' => $secret, 'refreshSecret' => $refresh] = $this->issue();

        $this->client->request('POST', self::ROTATE, server: ['REMOTE_ADDR' => self::ip(), 'HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::ROTATE, server: ['REMOTE_ADDR' => self::ip(), 'HTTP_AUTHORIZATION' => 'Bearer '.$refresh]);
        self::assertResponseStatusCodeSame(401);
        $this->assertStatus($refresh, 401);
        $this->assertCannotRefresh($secret);
        $this->client->getCookieJar()->clear();
        // Only the cookie is read.
        $this->client->jsonRequest('POST', self::REFRESH.'?refresh_token='.$refresh, ['refresh_token' => $refresh], ['REMOTE_ADDR' => self::ip(), 'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_AUTHORIZATION' => 'Bearer '.$refresh]);
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->row($refresh)['rotated_at']);
        // A token without refresh cookie, in the cookie.
        $bearer = self::getContainer()->get(ApiTokenIssuer::class)->issue($this->owner(), 'x', ApiTokenOrigin::WEB, lifetimeMinutes: 15, sessionExpiresAt: new \DateTimeImmutable('+1 day'));
        self::assertNull($bearer['refreshSecret']);
        $this->assertCannotRefresh($bearer['secret']);
    }

    public function testLogoutEndsTheSession(): void
    {
        ['token' => $token, 'secret' => $secret, 'refreshSecret' => $refresh] = $this->issue();
        $this->client->request('DELETE', self::TOKENS.'/'.$token->getId(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseStatusCodeSame(204);

        $this->assertCannotRefresh($refresh);
    }

    public function testCredentialChangeAndRefusedAccountEndTheSession(): void
    {
        ['refreshSecret' => $refresh] = $this->issue();
        // Direct update: the revocation listener does not run, the refresh checks the account by itself.
        self::connection()->update('users', ['enabled' => 0], ['id' => $this->user->getId()]);
        self::em()->clear();
        $this->assertCannotRefresh($refresh);
        self::connection()->update('users', ['enabled' => 1], ['id' => $this->user->getId()]);
        self::em()->clear();

        $user = $this->owner();
        $user->setPlainPassword('New-password-2026!');
        self::em()->flush();
        self::assertNotNull($this->row($refresh)['revoked_at']);
        $this->assertCannotRefresh($refresh);
    }

    public function testSecretsStaySecretInTheDatabase(): void
    {
        ['refreshSecret' => $old] = $this->issue();
        $access = $this->refresh($old)['token'];
        $refresh = (string) $this->responseCookie()?->getValue();

        $rows = (string) json_encode(self::connection()->fetchAllAssociative('SELECT * FROM api_tokens WHERE family = ?', [$this->row($old)['family']]));
        $sealed = (string) base64_decode((string) $this->row($old)['sealed_successor'], true);
        foreach ([$old, $access, $refresh] as $secret) {
            self::assertStringNotContainsString(substr($secret, 4), $rows);
            self::assertStringNotContainsString(substr($secret, 4), $sealed);
        }
        self::assertSame(ApiTokenIssuer::hashSecret($refresh), $this->row($refresh)['refresh_hash']);
    }

    public function testRefreshIsRateLimitedPerIp(): void
    {
        $ip = self::ip();
        $factory = self::getContainer()->get('limiter.'.CliTokenRefreshController::LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        self::assertTrue($factory->create('ip_'.$ip)->consume(120)->isAccepted());
        ['refreshSecret' => $refresh] = $this->issue();

        $this->refresh($refresh, ['HTTP_ORIGIN' => self::ORIGIN, 'REMOTE_ADDR' => $ip]);
        self::assertResponseStatusCodeSame(429);
        self::assertNull($this->row($refresh)['rotated_at']);
    }

    /**
     * The other tests use plain HTTP requests, as behind a proxy missing from trusted_proxies: their cookie is secure.
     */
    public function testCookieIsOnlyInsecureOnLocalhost(): void
    {
        $cookie = self::getContainer()->get(RefreshCookie::class)->create(Request::create('http://localhost/'), 'http://localhost:5173', 'x', new \DateTimeImmutable('+1 day'));

        self::assertStringStartsWith('roadiz_refresh_', $cookie->getName());
        self::assertFalse($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
    }

    private function owner(): User
    {
        return self::em()->find(User::class, $this->user->getId()) ?? $this->user;
    }

    /**
     * @return array{token: \RZ\Roadiz\ApiBundle\Entity\ApiToken, secret: string, refreshSecret: string}
     */
    private function issue(bool $readOnly = false, bool $administration = true, ?\DateTimeImmutable $sessionExpiresAt = null): array
    {
        $issued = self::getContainer()->get(ApiTokenIssuer::class)->issue(
            $this->owner(),
            'Back-office',
            ApiTokenOrigin::WEB,
            $readOnly,
            lifetimeMinutes: 15,
            administration: $administration,
            sessionExpiresAt: $sessionExpiresAt ?? new \DateTimeImmutable('+24 hours'),
            refreshToken: true,
        );
        self::assertIsString($issued['refreshSecret']);

        return $issued;
    }

    private function consent(): string
    {
        self::loginRecently($this->client, self::persona(Persona::EDITOR));
        $crawler = $this->client->request('GET', '/rz-admin/cli/authorize?'.http_build_query([
            'response_type' => 'code', 'client_name' => 'Back-office', 'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'state' => 'web-state',
        ]));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('15 minutes, renewed by the application up to 24 hours', $crawler->filter('.content-cli-authorize')->text());
        $this->client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseStatusCodeSame(302);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /**
     * @return array<string, mixed>
     */
    private function exchange(string $code): array
    {
        $this->client->jsonRequest('POST', self::EXCHANGE, [
            'code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT_URI,
        ], ['REMOTE_ADDR' => self::ip(), 'HTTP_ORIGIN' => self::ORIGIN]);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function refresh(string $refresh, array $server = ['HTTP_ORIGIN' => self::ORIGIN]): array
    {
        // The cookie of a former response never replaces the one under test. Not secure here: the client uses plain HTTP.
        $this->client->getCookieJar()->clear();
        $name = RefreshCookie::name(self::ORIGIN);
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie($name, $refresh, null, self::REFRESH));
        $this->client->request('POST', self::REFRESH, server: ['REMOTE_ADDR' => self::ip(), 'HTTP_ACCEPT' => 'application/json', ...$server]);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function assertCannotRefresh(string $refresh): void
    {
        $data = $this->refresh($refresh);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('www-authenticate'));
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertArrayNotHasKey('token', $data);
        // The useless cookie is removed.
        self::assertTrue($this->responseCookie()?->isCleared());
    }

    private function responseCookie(): ?Cookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if (str_contains($cookie->getName(), 'roadiz_refresh_')) {
                return $cookie;
            }
        }

        return null;
    }

    private function assertStatus(string $secret, int $status): void
    {
        $this->client->request('GET', self::TOKENS, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseStatusCodeSame($status);
    }

    private static function ip(): string
    {
        return '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $refresh): array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM api_tokens WHERE refresh_hash = ?', [ApiTokenIssuer::hashSecret($refresh)]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, string> $dates
     */
    private function update(string $refresh, array $dates): void
    {
        self::connection()->update('api_tokens', array_map(static fn (string $date) => (new \DateTimeImmutable($date))->format('Y-m-d H:i:s'), $dates), ['refresh_hash' => ApiTokenIssuer::hashSecret($refresh)]);
        self::em()->clear();
    }
}
