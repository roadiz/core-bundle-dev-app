<?php

declare(strict_types=1);

namespace App\Tests\Api\Cli;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Repository\ApiAuthorizationCodeRepository;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\ApiBundle\Token\AuthorizationCodeService;
use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;
use RZ\Roadiz\ApiBundle\Token\RefreshCookie;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Browser login flow of a browser application (public client, no secret): redirect URI declared
 * in `roadiz_api.admin.web_redirect_uris` (https://admin.example.test/auth/callback in the test
 * environment), matched exactly, token of `web_token_lifetime` minutes (15 by default) that the
 * application cannot choose.
 */
final class WebBrowserAuthorizationTest extends WebTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string AUTHORIZE = '/rz-admin/cli/authorize';
    private const string EXCHANGE = '/api/cli/token/exchange';
    // RFC 7636, appendix B.
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const string ORIGIN = 'https://admin.example.test';
    private const string REDIRECT_URI = self::ORIGIN.'/auth/callback';
    private const string INVALID_GRANT = 'Invalid, expired or already used authorization code.';

    /**
     * @param array<string, string|null> $override null removes the parameter
     */
    private static function authorizeUrl(array $override = []): string
    {
        return self::AUTHORIZE.'?'.http_build_query(array_filter([
            'response_type' => 'code',
            'client_name' => 'Back-office',
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'web-state',
            ...$override,
        ], static fn (?string $value): bool => null !== $value));
    }

    /**
     * @param array<string, string|null> $override
     */
    private static function consent(KernelBrowser $client, array $override = []): string
    {
        $crawler = $client->request('GET', self::authorizeUrl($override));
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));

        self::assertResponseStatusCodeSame(302);
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT_URI.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('web-state', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function exchange(KernelBrowser $client, string $code, string $redirectUri = self::REDIRECT_URI): array
    {
        $client->jsonRequest('POST', self::EXCHANGE, [
            'code' => $code,
            'code_verifier' => self::VERIFIER,
            'redirect_uri' => $redirectUri,
        ], ['REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254), 'HTTP_ORIGIN' => self::ORIGIN]);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function assertInvalidGrant(array $data): void
    {
        self::assertResponseStatusCodeSame(400);
        self::assertSame(self::INVALID_GRANT, $data['detail'] ?? null);
        self::assertArrayNotHasKey('token', $data);
    }

    public function testFullFlowIssuesAShortLivedWebToken(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));

        $crawler = $client->request('GET', self::authorizeUrl(['read_only' => '1']));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        $text = $crawler->filter('.content-cli-authorize')->text();
        self::assertStringContainsString('Back-office', $text);
        self::assertStringContainsString(self::ORIGIN, $text);
        self::assertStringContainsString('15 minutes, renewed by the application up to 24 hours', $text);

        $client->submit($crawler->filter('button[name=decision][value=allow]')->form(['password' => PersonaStory::TEST_PASSWORD]));
        self::assertResponseStatusCodeSame(302);
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);

        $data = self::exchange($client, $query['code']);
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertMatchesRegularExpression('/^rzp_[0-9a-f]{64}$/', $data['token']);
        self::assertSame('Back-office', $data['name']);
        self::assertTrue($data['readOnly']);
        self::assertSame(ApiTokenOrigin::WEB->value, $data['createdFrom']);
        // web_token_lifetime: 15 minutes, not token_default_lifetime days.
        self::assertEqualsWithDelta((new \DateTimeImmutable('+15 minutes'))->getTimestamp(), (new \DateTimeImmutable($data['expiresAt']))->getTimestamp(), 60);
        // web_session_max_lifetime: 24 hours from the consent.
        self::assertEqualsWithDelta((new \DateTimeImmutable('+24 hours'))->getTimestamp(), (new \DateTimeImmutable($data['sessionExpiresAt']))->getTimestamp(), 60);

        $client->request('GET', '/api/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$data['token'], 'HTTP_ORIGIN' => self::ORIGIN]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('access-control-allow-origin', self::ORIGIN);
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

    /**
     * Without web_bearer_rotation, the session is its first token: the application has nothing to renew.
     */
    public function testSessionEndsWithItsTokenWithoutBearerRotation(): void
    {
        $container = self::getContainer();
        $service = new AuthorizationCodeService(
            $container->get(EntityManagerInterface::class),
            $container->get(ApiAuthorizationCodeRepository::class),
            $container->get(ApiTokenIssuer::class),
            15,
            24,
            false,
            $container->get(RefreshCookie::class),
        );
        $user = self::persona(Persona::EDITOR);
        $request = AuthorizationRequest::fromParameters([
            'response_type' => 'code', 'code_challenge_method' => 'S256', 'code_challenge' => self::CHALLENGE,
            'redirect_uri' => self::REDIRECT_URI, 'state' => 'x',
        ], 90, [self::REDIRECT_URI]);

        $issued = $service->exchange($service->createCode($user, $request), self::VERIFIER, self::REDIRECT_URI);

        self::assertNotNull($issued);
        self::assertNull($issued['refreshSecret']);
        self::assertEquals($issued['token']->getExpiresAt(), $issued['token']->getSessionExpiresAt());
        self::assertEqualsWithDelta(time() + 15 * 60, $issued['token']->getExpiresAt()->getTimestamp(), 60);
    }

    public function testExpiredCodeIsRejected(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE api_authorization_codes SET expires_at = :past WHERE code_hash = :hash',
            ['past' => (new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s'), 'hash' => ApiTokenIssuer::hashSecret($code)],
        );

        self::assertInvalidGrant(self::exchange($client, $code));
    }

    public function testCodeIsBoundToItsRedirectUri(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $code = self::consent($client);

        self::assertInvalidGrant(self::exchange($client, $code, 'http://127.0.0.1:53682/callback'));
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'declared URI as prefix' => [['redirect_uri' => self::REDIRECT_URI.'/next']];
        yield 'declared URI with suffix' => [['redirect_uri' => self::REDIRECT_URI.'x']];
        yield 'declared origin only' => [['redirect_uri' => self::ORIGIN.'/']];
        yield 'query' => [['redirect_uri' => self::REDIRECT_URI.'?next=https://attacker.test']];
        yield 'empty query' => [['redirect_uri' => self::REDIRECT_URI.'?']];
        yield 'fragment' => [['redirect_uri' => self::REDIRECT_URI.'#x']];
        yield 'other host' => [['redirect_uri' => 'https://attacker.test/auth/callback']];
        yield 'suffixed host' => [['redirect_uri' => 'https://admin.example.test.attacker.test/auth/callback']];
        yield 'plain http' => [['redirect_uri' => 'http://admin.example.test/auth/callback']];
        yield 'other port' => [['redirect_uri' => 'https://admin.example.test:8443/auth/callback']];
        yield 'user info' => [['redirect_uri' => 'https://attacker.test@admin.example.test/auth/callback']];
        yield 'upper case host' => [['redirect_uri' => 'https://ADMIN.example.test/auth/callback']];
        yield 'lifetime requested' => [['expires_in' => '1']];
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
        self::assertFalse($client->getResponse()->headers->has('Location'));
        self::assertCount(0, $crawler->filter('button[name=decision]'));
    }

    public function testLifetimeCannotBeAddedOnConsent(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::EDITOR));
        $crawler = $client->request('GET', self::authorizeUrl());
        $form = $crawler->filter('button[name=decision][value=allow]')->form();

        $client->request('POST', self::AUTHORIZE, [...$form->getValues(), 'decision' => 'allow', 'expires_in' => '90']);

        self::assertResponseStatusCodeSame(400);
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }

    public function testPublicUserIsRefused(): void
    {
        $client = self::createClient();
        self::loginRecently($client, self::persona(Persona::PUBLIC_USER));

        $client->request('GET', self::authorizeUrl());
        self::assertResponseStatusCodeSame(403);
    }

    public function testRoleRemovedBetweenConsentAndExchangeGetsNoToken(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('web_browser_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword(PersonaStory::TEST_PASSWORD);
        $em->persist($user);
        $em->flush();
        self::loginRecently($client, $user);
        $code = self::consent($client);

        self::getContainer()->get('security.token_storage')->setToken(null);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        $user->setUserRoles([]);
        $em->flush();

        self::assertInvalidGrant(self::exchange($client, $code));
    }
}
