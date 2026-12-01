<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The dev app registers RoadizApiBundle with an unchanged 2.7 security.yaml and the
 * surface left disabled: the kernel boots and exposes no administration surface.
 */
final class AdminSurfaceDisabledTest extends KernelTestCase
{
    public function testKernelBootsWithoutAdminSurface(): void
    {
        $container = static::getContainer();

        self::assertFalse($container->getParameter('roadiz_api.admin.enabled'));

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
