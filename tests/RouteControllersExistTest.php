<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A route pointing to a missing controller method answers 500.
 */
final class RouteControllersExistTest extends KernelTestCase
{
    public function testEveryRouteControllerMethodExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        $missing = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $controller = $route->getDefault('_controller');
            if (!\is_string($controller) || !str_contains($controller, '::')) {
                continue;
            }
            [$class, $method] = explode('::', $controller, 2);
            if (class_exists($class) && !method_exists($class, $method)) {
                $missing[] = $name.' => '.$controller;
            }
        }

        self::assertSame([], $missing);
    }
}
