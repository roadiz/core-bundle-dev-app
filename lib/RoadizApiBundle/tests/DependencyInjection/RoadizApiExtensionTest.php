<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection;

use Nelmio\CorsBundle\DependencyInjection\NelmioCorsExtension;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\State\SignalProcessor;
use RZ\Roadiz\ApiBundle\DependencyInjection\RoadizApiExtension;
use RZ\Roadiz\ApiBundle\EventSubscriber\UserTokensMenuSubscriber;
use RZ\Roadiz\ApiBundle\Routing\RoadizApiRouteLoader;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RoadizApiExtensionTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function prepend(array $config, bool $withCors = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        if ($withCors) {
            $container->registerExtension(new NelmioCorsExtension());
        }
        $extension = new RoadizApiExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension('roadiz_api', $config);
        $extension->prepend($container);

        return $container;
    }

    public function testDisabledByDefaultAddsNoApiPlatformMapping(): void
    {
        $container = $this->prepend([]);

        self::assertSame([], $container->getExtensionConfig('api_platform'));
        self::assertSame([], $container->getExtensionConfig('framework'));
    }

    public function testEnabledPrependsReadAndWriteLimiters(): void
    {
        $limiters = $this->prepend(['admin' => ['enabled' => true]])->getExtensionConfig('framework')[0]['rate_limiter'] ?? null;

        self::assertIsArray($limiters);
        self::assertSame(600, $limiters[AdminRateLimitListener::LIMITER]['limit'] ?? null);
        self::assertSame(60, $limiters[AdminRateLimitListener::WRITE_LIMITER]['limit'] ?? null);
        self::assertSame(30, $limiters[AdminRateLimitListener::COSTLY_LIMITER]['limit'] ?? null);
        self::assertSame(10, $limiters[SignalProcessor::EVALUATE_LIMITER]['limit'] ?? null);
    }

    public function testEnabledPrependsAdminResourcesMapping(): void
    {
        $container = $this->prepend(['admin' => ['enabled' => true]]);

        $paths = $container->getExtensionConfig('api_platform')[0]['mapping']['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertCount(1, $paths);
        self::assertSame(realpath(\dirname(__DIR__, 2).'/config/admin_resources'), realpath($paths[0]));
    }

    public function testIsAdminEnabledIsReadableAtPrependTime(): void
    {
        self::assertTrue(RoadizApiExtension::isAdminEnabled($this->prepend(['admin' => ['enabled' => true]])));
        self::assertFalse(RoadizApiExtension::isAdminEnabled($this->prepend([])));
        self::assertFalse(RoadizApiExtension::isAdminEnabled(new ContainerBuilder()));
    }

    public function testEnvPlaceholderIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->prepend(['admin' => ['enabled' => '%env(bool:ROADIZ_API_ADMIN_ENABLED)%']]);
    }

    public function testLoadAlwaysRegistersRouteLoader(): void
    {
        foreach ([false, true] as $enabled) {
            $container = new ContainerBuilder();
            (new RoadizApiExtension())->load([['admin' => ['enabled' => $enabled]]], $container);

            self::assertSame($enabled, $container->getParameter('roadiz_api.admin.enabled'));
            self::assertTrue($container->getDefinition(RoadizApiRouteLoader::class)->hasTag('routing.loader'));
            // Its links have no route while the surface is disabled.
            self::assertSame($enabled, $container->hasDefinition(UserTokensMenuSubscriber::class));
        }
    }

    public function testNoCorsOriginsPrependsNoCorsPath(): void
    {
        self::assertSame([], $this->prepend(['admin' => ['enabled' => true]])->getExtensionConfig('nelmio_cors'));
        self::assertSame([], $this->prepend(['admin' => ['enabled' => true]], withCors: false)->getExtensionConfig('nelmio_cors'));
        // Disabled surface: no CORS path either.
        self::assertSame([], $this->prepend(['admin' => ['cors_allow_origins' => ['https://admin.example.com']]])->getExtensionConfig('nelmio_cors'));
    }

    public function testCorsOriginsPrependAnchoredAdminPath(): void
    {
        $container = $this->prepend(['admin' => [
            'enabled' => true,
            'cors_allow_origins' => ['https://admin.example.com', 'http://localhost:5173'],
        ]]);

        $path = $container->getExtensionConfig('nelmio_cors')[0]['paths']['^/api/(admin|cli)/'] ?? null;
        self::assertIsArray($path);
        self::assertTrue($path['origin_regex']);
        self::assertSame(['^https\://admin\.example\.com$', '^http\://localhost\:5173$'], $path['allow_origin']);
        foreach ($path['allow_origin'] as $pattern) {
            self::assertSame(0, preg_match('{'.$pattern.'}i', 'https://admin.example.com.evil.test'));
            self::assertSame(0, preg_match('{'.$pattern.'}i', 'https://adminxexample.com'));
        }
    }

    public function testOnlyRefreshCookiePathsAllowCredentials(): void
    {
        $container = $this->prepend(['admin' => [
            'enabled' => true,
            'cors_allow_origins' => ['https://admin.example.com', 'https://central.example.org'],
            'web_redirect_uris' => ['https://central.example.org/callback'],
            'web_cookie_redirect_uris' => ['https://admin.example.com/auth/callback'],
        ]]);

        $paths = $container->getExtensionConfig('nelmio_cors')[0]['paths'];
        // The first matching path is used.
        self::assertSame(['^/api/cli/token/refresh$', '^/api/cli/token/exchange$', '^/api/(admin|cli)/'], array_keys($paths));
        self::assertSame(['^https\://admin\.example\.com$'], $paths['^/api/cli/token/refresh$']['allow_origin']);
        self::assertTrue($paths['^/api/cli/token/refresh$']['allow_credentials']);
        self::assertArrayNotHasKey('allow_credentials', $paths['^/api/(admin|cli)/']);
    }

    public function testCorsOriginsRequireNelmioCors(): void
    {
        $this->expectException(\LogicException::class);

        $this->prepend(['admin' => ['enabled' => true, 'cors_allow_origins' => ['https://admin.example.com']]], withCors: false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidOriginProvider(): iterable
    {
        yield 'wildcard' => ['*'];
        yield 'plain http' => ['http://admin.example.com'];
        yield 'path' => ['https://admin.example.com/'];
        yield 'uppercase' => ['https://Admin.example.com'];
        yield 'regex' => ['^https://.*\.example\.com$'];
        yield 'null origin' => ['null'];
        yield 'env placeholder' => ['%env(ADMIN_ORIGIN)%'];
    }

    /**
     * @dataProvider invalidOriginProvider
     */
    public function testInvalidCorsOriginIsRejected(string $origin): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->prepend(['admin' => ['enabled' => true, 'cors_allow_origins' => [$origin]]]);
    }

    public function testWebRedirectUrisAndLifetimeAreLoaded(): void
    {
        $container = new ContainerBuilder();
        (new RoadizApiExtension())->load([['admin' => [
            'cors_allow_origins' => ['https://admin.example.com'],
            'web_redirect_uris' => ['https://admin.example.com/auth/callback'],
        ]]], $container);

        self::assertSame(['https://admin.example.com/auth/callback'], $container->getParameter('roadiz_api.admin.web_redirect_uris'));
        self::assertSame(15, $container->getParameter('roadiz_api.admin.web_token_lifetime'));
        self::assertSame(24, $container->getParameter('roadiz_api.admin.web_session_max_lifetime'));
        self::assertSame([], $container->getParameter('roadiz_api.admin.web_cookie_redirect_uris'));
        self::assertFalse($container->getParameter('roadiz_api.admin.web_bearer_rotation'));
    }

    /**
     * A site that only sets web_token_lifetime, up to its maximum, keeps a valid configuration.
     */
    public function testLongestTokenLifetimeFitsInTheDefaultSession(): void
    {
        $container = new ContainerBuilder();
        (new RoadizApiExtension())->load([['admin' => ['web_token_lifetime' => 1440]]], $container);

        self::assertSame(1440, $container->getParameter('roadiz_api.admin.web_token_lifetime'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidWebClientProvider(): iterable
    {
        $origins = ['cors_allow_origins' => ['https://admin.example.com']];
        yield 'origin not allowed for CORS' => [['web_redirect_uris' => ['https://other.example.com/auth/callback']] + $origins];
        yield 'no CORS origin' => [['web_redirect_uris' => ['https://admin.example.com/auth/callback']]];
        yield 'cookie origin not allowed for CORS' => [['web_cookie_redirect_uris' => ['https://other.example.com/auth/callback']] + $origins];
        yield 'long-lived token with a cookie' => [['web_cookie_redirect_uris' => ['https://admin.example.com/b'], 'web_token_lifetime' => 61] + $origins];
        yield 'origin with and without cookie' => [['web_redirect_uris' => ['https://admin.example.com/a'], 'web_cookie_redirect_uris' => ['https://admin.example.com/b']] + $origins];
        yield 'query' => [['web_redirect_uris' => ['https://admin.example.com/auth/callback?x=1']] + $origins];
        yield 'fragment' => [['web_redirect_uris' => ['https://admin.example.com/auth/callback#x']] + $origins];
        yield 'no path' => [['web_redirect_uris' => ['https://admin.example.com']] + $origins];
        yield 'user info' => [['web_redirect_uris' => ['https://user@admin.example.com/auth/callback']] + $origins];
        yield 'loopback native callback' => [['web_redirect_uris' => ['http://127.0.0.1:5173/callback'], 'cors_allow_origins' => ['http://127.0.0.1:5173']]];
        yield 'plain http' => [['web_redirect_uris' => ['http://admin.example.com/auth/callback']] + $origins];
        yield 'lifetime above a day' => [['web_token_lifetime' => 1441]];
        yield 'lifetime under five minutes' => [['web_token_lifetime' => 4]];
        yield 'session above a week' => [['web_session_max_lifetime' => 169]];
        yield 'session shorter than its token' => [['web_token_lifetime' => 61, 'web_session_max_lifetime' => 1]];
    }

    /**
     * @param array<string, mixed> $admin
     *
     * @dataProvider invalidWebClientProvider
     */
    public function testInvalidWebClientIsRejected(array $admin): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new RoadizApiExtension())->load([['admin' => $admin]], new ContainerBuilder());
    }

    public function testAdministrationRoles(): void
    {
        $container = new ContainerBuilder();
        (new RoadizApiExtension())->load([], $container);
        $defaults = $container->getParameter('roadiz_api.admin.administration_roles');
        self::assertIsArray($defaults);
        self::assertContains('ROLE_SUPERADMIN', $defaults);
        self::assertContains('ROLE_ACCESS_SETTINGS', $defaults);
        // Detaching a node from its realm makes it public, as changing the privacy of a document.
        self::assertContains('ROLE_ACCESS_REALM_NODES', $defaults);

        // A configured list replaces the default one, ROLE_SUPERADMIN excepted.
        foreach ([['ROLE_SUPERADMIN', 'ROLE_PROJECT_ADMIN'], ['ROLE_PROJECT_ADMIN']] as $roles) {
            $container = new ContainerBuilder();
            (new RoadizApiExtension())->load([['admin' => ['administration_roles' => $roles]]], $container);
            self::assertSame(['ROLE_SUPERADMIN', 'ROLE_PROJECT_ADMIN'], $container->getParameter('roadiz_api.admin.administration_roles'));
        }

        // Extra roles complete the list, default or not.
        $container = new ContainerBuilder();
        (new RoadizApiExtension())->load([['admin' => ['extra_administration_roles' => ['ROLE_PROJECT_ADMIN', 'ROLE_ACCESS_SETTINGS']]]], $container);
        self::assertSame([...$defaults, 'ROLE_PROJECT_ADMIN'], $container->getParameter('roadiz_api.admin.administration_roles'));
    }

    /**
     * @return iterable<string, array{array<string, list<string>>}>
     */
    public static function invalidAdministrationRolesProvider(): iterable
    {
        yield 'empty list' => [['administration_roles' => []]];
        foreach (['ACCESS_USERS', 'ROLE_BACKEND_USER', 'ROLE_USER'] as $invalid) {
            yield $invalid => [['administration_roles' => [$invalid]]];
            yield 'extra '.$invalid => [['extra_administration_roles' => [$invalid]]];
        }
    }

    /**
     * @param array<string, list<string>> $admin
     *
     * @dataProvider invalidAdministrationRolesProvider
     */
    public function testInvalidAdministrationRolesAreRejected(array $admin): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new RoadizApiExtension())->load([['admin' => $admin]], new ContainerBuilder());
    }
}
