<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Conventions of the administration surface: problem+json errors (API Platform or not),
 * `Cache-Control: no-store, private`, pagination, translations, read rate limit.
 */
final class AdminConventionsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testInvalidTokenIsProblemJson(): void
    {
        self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => 'rzp_'.str_repeat('0', 64)]);

        self::assertSame(['type' => '/errors/401', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Unauthorized'], self::assertProblemJson(401));
        self::assertResponseHeaderSame('www-authenticate', 'Bearer error="invalid_token",error_description="Invalid credentials."');
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    /**
     * Rejected before the firewall (router): still problem+json and never stored.
     */
    public function testUnknownRouteIsProblemJson(): void
    {
        foreach (['/api/admin/does-not-exist', '/api/cli/does-not-exist'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);

            self::assertProblemJson(404);
            self::assertResponseHeaderSame('cache-control', 'no-store, private');
        }
    }

    public function testCliTokenErrorsAreProblemJson(): void
    {
        self::createClient()->request('POST', '/api/cli/token', ['body' => 'username=x', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']]);

        self::assertStringContainsString('JSON body', (string) (self::assertProblemJson(400)['detail'] ?? ''));
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    public function testTranslationsDefaultFirst(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/translations', [
            'auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $members = $response->toArray()['hydra:member'];
        $expected = self::getContainer()->get('doctrine')->getConnection()
            ->fetchFirstColumn('SELECT locale FROM translations ORDER BY default_translation DESC, locale ASC, id ASC');
        self::assertSame($expected, array_column($members, 'locale'));
        self::assertTrue($members[0]['defaultTranslation']);
        self::assertSame(['@id', '@type', 'id', 'locale', 'name', 'defaultTranslation', 'available', 'overrideLocale'], array_keys($members[0]));

        self::createClient()->request('GET', $members[0]['@id'], ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertResponseIsSuccessful();
        self::createClient()->request('GET', '/api/admin/translations/999999999', ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertProblemJson(404);
    }

    public function testPersonalTokensArePaginated(): void
    {
        $secret = self::personaApiToken(Persona::DELETER)['secret'];
        self::personaApiToken(Persona::DELETER);
        self::personaApiToken(Persona::DELETER);

        $response = self::createClient()->request('GET', '/api/admin/me/tokens?itemsPerPage=2', ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertCount(2, $collection['hydra:member']);
        self::assertGreaterThanOrEqual(3, $collection['hydra:totalItems']);
        self::assertArrayHasKey('hydra:next', $collection['hydra:view']);
    }

    /**
     * Reads are limited per user, whatever the token: 429 problem+json with Retry-After.
     */
    public function testReadsAreRateLimitedPerUser(): void
    {
        $user = self::persona(Persona::PUBLISHER);
        $factory = self::getContainer()->get('limiter.'.AdminRateLimitListener::LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create('user_'.$user->getUserIdentifier());
        $limiter->reset();

        try {
            self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret']]);
            self::assertResponseIsSuccessful();

            // Exhaust the remaining budget, then try with another token of the same user.
            self::assertTrue($limiter->consume($limiter->consume(0)->getRemainingTokens())->isAccepted());
            $response = self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret']]);

            self::assertProblemJson(429);
            self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
            self::assertResponseHeaderSame('cache-control', 'no-store, private');

            // Another user is not limited.
            self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
            self::assertResponseIsSuccessful();
        } finally {
            $limiter->reset();
        }
    }
}
