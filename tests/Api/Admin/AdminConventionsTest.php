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
 * `Cache-Control: no-store, private`, pagination, translations, read and write rate limits.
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

    /**
     * The router and the firewall decode the path: so does the listener, or the response could be stored.
     */
    public function testEncodedPathIsNeverStored(): void
    {
        self::createClient()->request('GET', '/api/%61dmin/me', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        self::createClient()->request('GET', '/api%2Fadmin/does-not-exist');
        self::assertProblemJson(404);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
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

            // Same document on a route with its own format.
            self::createClient()->request('GET', '/api/admin/docs.jsonopenapi', ['auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret']]);
            self::assertProblemJson(429);

            // Another user is not limited.
            self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
            self::assertResponseIsSuccessful();
        } finally {
            $limiter->reset();
        }
    }

    /**
     * Writes have their own budget: exhausting it refuses writes (dryRun included) with 429 and
     * Retry-After, while reads of the same user keep working.
     */
    public function testWritesAreRateLimitedIndependentlyOfReads(): void
    {
        $user = self::persona(Persona::PUBLISHER);
        $container = self::getContainer();
        $readFactory = $container->get('limiter.'.AdminRateLimitListener::LIMITER);
        $writeFactory = $container->get('limiter.'.AdminRateLimitListener::WRITE_LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $readFactory);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $writeFactory);
        $readLimiter = $readFactory->create('user_'.$user->getUserIdentifier());
        $writeLimiter = $writeFactory->create('user_'.$user->getUserIdentifier());
        $readLimiter->reset();
        $writeLimiter->reset();
        $secret = self::personaApiToken(Persona::PUBLISHER)['secret'];

        try {
            // A write consumes the write budget only.
            $readBefore = $readLimiter->consume(0)->getRemainingTokens();
            $writeBefore = $writeLimiter->consume(0)->getRemainingTokens();
            self::createClient()->request('DELETE', '/api/admin/me/tokens/999999999', ['auth_bearer' => $secret]);
            self::assertResponseStatusCodeSame(404);
            self::assertSame($readBefore, $readLimiter->consume(0)->getRemainingTokens());
            self::assertSame($writeBefore - 1, $writeLimiter->consume(0)->getRemainingTokens());

            self::assertTrue($writeLimiter->consume($writeLimiter->consume(0)->getRemainingTokens())->isAccepted());
            $response = self::createClient()->request('DELETE', '/api/admin/me/tokens/999999999?dryRun=1', ['auth_bearer' => $secret]);
            self::assertProblemJson(429);
            self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));

            // Reads are not affected.
            self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
        } finally {
            $readLimiter->reset();
            $writeLimiter->reset();
        }
    }

    /**
     * Costly reads (usage, usage counts, reports, exports) have their own budget: exhausting it
     * refuses them with 429, while other reads of the same user keep working.
     */
    public function testCostlyReadsAreRateLimitedIndependentlyOfReads(): void
    {
        $user = self::persona(Persona::PUBLISHER);
        $container = self::getContainer();
        $readFactory = $container->get('limiter.'.AdminRateLimitListener::LIMITER);
        $costlyFactory = $container->get('limiter.'.AdminRateLimitListener::COSTLY_LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $readFactory);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $costlyFactory);
        $readLimiter = $readFactory->create('user_'.$user->getUserIdentifier());
        $costlyLimiter = $costlyFactory->create('user_'.$user->getUserIdentifier());
        $readLimiter->reset();
        $costlyLimiter->reset();
        $secret = self::personaApiToken(Persona::PUBLISHER)['secret'];

        try {
            // A costly read consumes the costly budget only.
            $readBefore = $readLimiter->consume(0)->getRemainingTokens();
            $costlyBefore = $costlyLimiter->consume(0)->getRemainingTokens();
            self::createClient()->request('GET', '/api/admin/reports?counts=true', ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
            self::assertSame($readBefore, $readLimiter->consume(0)->getRemainingTokens());
            self::assertSame($costlyBefore - 1, $costlyLimiter->consume(0)->getRemainingTokens());

            self::assertTrue($costlyLimiter->consume($costlyLimiter->consume(0)->getRemainingTokens())->isAccepted());
            foreach (['/api/admin/nodes/usage_counts?id[]=1', '/api/admin/reports/missing_translations', '/api/admin/nodes/1/export'] as $uri) {
                $response = self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
                self::assertProblemJson(429);
                self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
            }

            // Other reads are not affected.
            self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=1', ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
        } finally {
            $readLimiter->reset();
            $costlyLimiter->reset();
        }
    }

    /**
     * Admin resources are left out of the public JSON-LD contexts, as of the public documentation:
     * the entrypoint context does not list them and their own context is a 404, public contexts
     * are still served.
     */
    public function testAdminResourcesHaveNoPublicJsonLdContext(): void
    {
        $response = self::createClient()->request('GET', '/api/contexts/Entrypoint', ['headers' => ['Accept' => 'application/ld+json']]);
        self::assertResponseIsSuccessful();
        $keys = array_keys($response->toArray()['@context']);
        self::assertContains('webResponse', $keys);
        self::assertSame([], array_values(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'admin'))));

        self::createClient()->request('GET', '/api/contexts/WebResponse', ['headers' => ['Accept' => 'application/ld+json']]);
        self::assertResponseIsSuccessful();
        foreach (['AdminNode', 'AdminApiToken', 'AdminUsage'] as $shortName) {
            self::createClient()->request('GET', '/api/contexts/'.$shortName, ['headers' => ['Accept' => 'application/ld+json']]);
            self::assertResponseStatusCodeSame(404);
        }
    }
}
