<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Routing;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Routing\RoadizApiRouteLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\HttpKernel\Config\FileLocator;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\YamlFileLoader;

final class RoadizApiRouteLoaderTest extends TestCase
{
    public function testSupportsOnlyItsType(): void
    {
        $loader = new RoadizApiRouteLoader(false);

        self::assertTrue($loader->supports('.', 'roadiz_api'));
        self::assertFalse($loader->supports('.', 'yaml'));
        self::assertFalse($loader->supports('.'));
    }

    public function testDisabledReturnsEmptyCollection(): void
    {
        $routes = (new RoadizApiRouteLoader(false))->load('.', 'roadiz_api');

        self::assertCount(0, $routes);
        self::assertEquals(
            [new ContainerParametersResource(['roadiz_api.admin.enabled' => false, 'roadiz_api.standalone_login' => false])],
            $routes->getResources()
        );
    }

    public function testEnabledImportsBundleRoutes(): void
    {
        $routesFile = \dirname(__DIR__, 2).'/config/routes.yaml';
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('locateResource')->with('@RoadizApiBundle/config/routes.yaml')->willReturn($routesFile);

        $loader = new RoadizApiRouteLoader(true);
        $loader->setResolver(new LoaderResolver([new YamlFileLoader(new FileLocator($kernel))]));
        $routes = $loader->load('.', 'roadiz_api');

        self::assertEquals([
            new FileResource($routesFile),
            new ContainerParametersResource(['roadiz_api.admin.enabled' => true, 'roadiz_api.standalone_login' => false]),
        ], $routes->getResources());
    }
}
