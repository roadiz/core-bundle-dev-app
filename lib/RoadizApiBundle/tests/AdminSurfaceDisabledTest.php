<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * A 2.7 project (LegacySecurityKernel): RoadizApiBundle registered, security.yaml unchanged
 * (no api_admin firewall), surface left disabled. The kernel boots and exposes no
 * administration surface.
 */
final class AdminSurfaceDisabledTest extends KernelTestCase
{
    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new LegacySecurityKernel('test', true);
    }

    public function testLegacyProjectBootsWithoutAdminSurface(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        self::assertFalse($container->getParameter('roadiz_api.admin.enabled'));
        self::assertFalse($container->has('security.firewall.map.config.api_admin'));
        self::assertFalse($container->has('limiter.roadiz_api_admin_read'));
        self::assertFalse($container->has('limiter.roadiz_api_admin_write'));
        self::assertFalse($container->has('limiter.roadiz_api_signal_evaluate'));
        // The back-office still limits the current password typed to change its own credentials (UserManager).
        self::assertTrue($container->has('limiter.current_password'));

        $directories = $container->getParameter('api_platform.resource_class_directories');
        self::assertIsArray($directories);
        foreach ($directories as $directory) {
            self::assertStringNotContainsString('admin_resources', $directory);
        }

        $router = $container->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        foreach ($router->getRouteCollection() as $name => $route) {
            self::assertDoesNotMatchRegularExpression('#^/api/(admin|cli)(/|$)#', $route->getPath(), $name);
        }
    }
}
