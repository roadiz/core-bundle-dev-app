<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminFirewallGuardPass;
use RZ\Roadiz\ApiBundle\Security\ApiTokenHandler;
use RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Tests\LegacySecurityKernel;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\UserChecker;
use Symfony\Bridge\Doctrine\DependencyInjection\Security\UserProvider\EntityFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Firewall definitions built by the real SecurityExtension, checked by the startup guard.
 */
final class AdminFirewallGuardPassTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function apiAdminFirewall(): array
    {
        return [
            'pattern' => '^/api/admin/',
            'stateless' => true,
            'provider' => 'roadiz_user_provider',
            'user_checker' => UserChecker::class,
            'access_token' => ['token_handler' => ApiTokenHandler::class],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function apiCliFirewall(): array
    {
        return [
            'pattern' => '^/api/cli/',
            'stateless' => true,
            'provider' => 'roadiz_user_provider',
            'user_checker' => UserChecker::class,
            'login_throttling' => ['max_attempts' => 3],
            'json_login' => [
                'check_path' => '/api/cli/token',
                'success_handler' => CliTokenSuccessHandler::class,
                'failure_handler' => CliLoginFailureHandler::class,
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $firewalls
     */
    private static function buildContainer(array $firewalls, bool $enabled = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ([
            'kernel.debug' => false,
            'kernel.charset' => 'UTF-8',
            'kernel.secret' => 'test',
            'kernel.project_dir' => __DIR__,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.cache_dir' => sys_get_temp_dir(),
            'kernel.environment' => 'test',
            'kernel.runtime_environment' => 'test',
            'kernel.container_class' => 'TestContainer',
            'kernel.bundles_metadata' => [],
            'kernel.bundles' => [],
        ] as $name => $value) {
            $container->setParameter($name, $value);
        }
        $extension = new SecurityExtension();
        $container->registerExtension($extension);
        (new SecurityBundle())->build($container);
        $extension->addUserProviderFactory(new EntityFactory('entity', 'doctrine.orm.security.user.provider'));
        $extension->load([[
            'providers' => [
                'roadiz_user_provider' => ['entity' => ['class' => User::class, 'property' => 'username']],
                'other_entity' => ['entity' => ['class' => \stdClass::class, 'property' => 'username']],
                'jwt' => ['memory' => null],
            ],
            'firewalls' => $firewalls,
        ]], $container);
        $container->setParameter('roadiz_api.admin.enabled', $enabled);

        return $container;
    }

    public function testSafeFirewallPasses(): void
    {
        $container = self::buildContainer([
            'dev' => ['pattern' => '^/_profiler/', 'security' => false],
            'api_cli' => self::apiCliFirewall(),
            'api_admin' => self::apiAdminFirewall() + ['login_throttling' => ['max_attempts' => 10]],
            'api' => ['pattern' => '^/api', 'stateless' => true, 'provider' => 'jwt'],
            'main' => ['provider' => 'jwt'],
        ]);

        (new AdminFirewallGuardPass())->process($container);
        self::addToAssertionCount(1);
    }

    public function testDisabledSurfaceIsNotChecked(): void
    {
        (new AdminFirewallGuardPass())->process(self::buildContainer([
            'api' => ['pattern' => '^/api', 'stateless' => true, 'provider' => 'jwt'],
        ], false));
        self::addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, string}>
     */
    public static function unsafeFirewallProvider(): iterable
    {
        $api = ['pattern' => '^/api', 'stateless' => true, 'provider' => 'jwt'];
        $admin = self::apiAdminFirewall();

        yield 'no api_admin firewall' => [['api' => $api], 'served by the "api" firewall'];
        yield 'api_admin after api' => [['api' => $api, 'api_admin' => $admin], 'served by the "api" firewall'];
        yield 'catch-all firewall before api_admin' => [['main' => ['provider' => 'jwt'], 'api_admin' => $admin], 'served by the "main" firewall'];
        yield 'pattern without trailing slash still served' => [['api_admin' => ['pattern' => '^/api/admins/'] + $admin, 'api' => $api], 'served by the "api" firewall'];
        yield 'stateful' => [['api_admin' => ['stateless' => false] + $admin], 'stateless'];
        yield 'security disabled' => [['api_admin' => ['pattern' => '^/api/admin/', 'security' => false]], 'stateless'];
        yield 'default user checker' => [['api_admin' => ['user_checker' => 'security.user_checker'] + $admin], 'user_checker'];
        yield 'JWT provider' => [['api_admin' => ['provider' => 'jwt'] + $admin], 'reload'];
        yield 'other entity provider' => [['api_admin' => ['provider' => 'other_entity'] + $admin], 'reload'];
        yield 'extra authenticator' => [['api_admin' => $admin + ['http_basic' => null]], 'only use the access_token'];
        yield 'switch_user' => [['api_admin' => $admin + ['switch_user' => true]], 'only use the access_token'];
        yield 'other token handler' => [['api_admin' => ['access_token' => ['token_handler' => 'some_handler']] + $admin], 'handler'];
        $cli = self::apiCliFirewall();
        $withCli = fn (array $cliFirewall): array => ['api_cli' => $cliFirewall, 'api_admin' => $admin, 'api' => $api];
        yield 'no api_cli firewall' => [['api_admin' => $admin, 'api' => $api], '"/api/cli/token" is served by the "api" firewall'];
        yield 'api_cli after api' => [['api_admin' => $admin, 'api' => $api, 'api_cli' => $cli], '"/api/cli/token" is served by the "api" firewall'];
        yield 'api_cli stateful' => [$withCli(['stateless' => false] + $cli), '"api_cli" firewall is not safe: the firewall must be enabled and stateless'];
        yield 'api_cli default user checker' => [$withCli(['user_checker' => 'security.user_checker'] + $cli), 'user_checker'];
        yield 'api_cli all users provider' => [$withCli(['provider' => 'jwt'] + $cli), 'reload'];
        yield 'api_cli without login_throttling' => [$withCli(array_diff_key($cli, ['login_throttling' => true])), 'with login_throttling'];
        yield 'api_cli with access_token' => [$withCli($cli + ['access_token' => ['token_handler' => ApiTokenHandler::class]]), 'only use json_login'];
        yield 'api_cli with switch_user' => [$withCli($cli + ['switch_user' => true]), 'only use json_login'];
        yield 'api_cli default success handler' => [$withCli(['json_login' => ['check_path' => '/api/cli/token', 'failure_handler' => CliLoginFailureHandler::class]] + $cli), 'success_handler'];
        yield 'api_cli default failure handler' => [$withCli(['json_login' => ['check_path' => '/api/cli/token', 'success_handler' => CliTokenSuccessHandler::class]] + $cli), 'failure_handler'];
        yield 'query string extractor' => [['api_admin' => ['access_token' => [
            'token_handler' => ApiTokenHandler::class,
            'token_extractors' => ['query_string'],
        ]] + $admin], 'Authorization header'];
    }

    /**
     * @param array<string, array<string, mixed>> $firewalls
     *
     * @dataProvider unsafeFirewallProvider
     */
    public function testUnsafeFirewallIsRejected(array $firewalls, string $message): void
    {
        $container = self::buildContainer($firewalls);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        (new AdminFirewallGuardPass())->process($container);
    }

    /**
     * End to end: enabling the surface on the unchanged 2.7 security.yaml makes the container
     * build fail.
     */
    public function testKernelWithLegacySecurityAndEnabledSurfaceDoesNotBoot(): void
    {
        $kernel = new LegacySecurityKernel('test', true, adminSurfaceEnabled: true);

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('served by the "api" firewall');
            $kernel->boot();
        } finally {
            $kernel->shutdown();
        }
    }
}
