<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Zenstruck\Foundry\Test\Factories;

/**
 * `roadiz_api.admin.cors_allow_origins` (https://admin.example.test in the test environment):
 * only the listed origins get CORS headers on /api/admin/ and /api/cli/, and only there.
 */
final class AdminCorsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string ALLOWED = 'https://admin.example.test';

    /**
     * @return iterable<string, array{string, string, string|null}> URI, Origin, expected Access-Control-Allow-Origin
     */
    public static function preflightProvider(): iterable
    {
        yield 'admin, allowed origin' => ['/api/admin/me', self::ALLOWED, self::ALLOWED];
        yield 'cli exchange, allowed origin' => ['/api/cli/token/exchange', self::ALLOWED, self::ALLOWED];
        yield 'cli rotation, allowed origin' => ['/api/cli/token/rotate', self::ALLOWED, self::ALLOWED];
        yield 'cli rotation, other origin' => ['/api/cli/token/rotate', 'https://evil.example.test', null];
        yield 'cli refresh, application with a cookie' => ['/api/cli/token/refresh', 'https://same-site.example.test', 'https://same-site.example.test'];
        yield 'cli refresh, application without cookie' => ['/api/cli/token/refresh', self::ALLOWED, null];
        yield 'admin, other origin' => ['/api/admin/me', 'https://evil.example.test', null];
        yield 'admin, allowed origin as prefix' => ['/api/admin/me', self::ALLOWED.'.evil.test', null];
        yield 'admin, allowed host over http' => ['/api/admin/me', 'http://admin.example.test', null];
        // Project origin (dev .env): not listed, so refused on the admin surface.
        yield 'admin, project origin' => ['/api/admin/me', 'http://localhost:3000', null];
        yield 'public api, admin origin' => ['/api/nodes_sources', self::ALLOWED, null];
    }

    /**
     * @dataProvider preflightProvider
     */
    public function testPreflight(string $uri, string $origin, ?string $allowOrigin): void
    {
        $client = self::createClient();
        $client->request('OPTIONS', $uri, ['headers' => [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'PATCH',
            'Access-Control-Request-Headers' => 'authorization, content-type',
        ]]);

        $headers = $client->getResponse()?->getHeaders(false) ?? [];
        self::assertSame($allowOrigin, $headers['access-control-allow-origin'][0] ?? null);
        if (null !== $allowOrigin && str_starts_with($uri, '/api/admin/')) {
            self::assertResponseStatusCodeSame(200);
            self::assertStringContainsString('PATCH', $headers['access-control-allow-methods'][0] ?? '');
            self::assertSame('authorization, content-type, if-match', $headers['access-control-allow-headers'][0] ?? null);
        }
    }

    public function testActualRequestFromAllowedOrigin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/admin/me', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            'headers' => ['Origin' => self::ALLOWED],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('access-control-allow-origin', self::ALLOWED);
        self::assertResponseHeaderNotSame('access-control-allow-credentials', 'true');
        self::assertResponseHeaderSame('access-control-expose-headers', 'etag, link, retry-after, www-authenticate');
    }

    public function testActualRequestFromOtherOriginGetsNoCorsHeader(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/admin/me', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            'headers' => ['Origin' => 'https://evil.example.test'],
        ]);

        // CORS only tells the browser not to expose the response: the token still authenticates.
        self::assertResponseStatusCodeSame(200);
        self::assertResponseNotHasHeader('access-control-allow-origin');
    }
}
