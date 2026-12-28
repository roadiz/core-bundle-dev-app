<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * `prod` keeps the api_admin firewall in security.yaml with the surface disabled: the container
 * compiles (the token handler is always registered) and no administration route exists.
 */
final class AdminSurfaceProdTest extends KernelTestCase
{
    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new ProdKernel('prod', false);
    }

    public function testProdCompilesWithSecurityBlockAndDisabledSurface(): void
    {
        // debug: false never checks cache freshness: always compile from scratch.
        (new Filesystem())->remove((new ProdKernel('prod', false))->getCacheDir());
        $kernel = self::bootKernel();
        $container = $kernel->getContainer();

        self::assertFalse($container->getParameter('roadiz_api.admin.enabled'));
        $router = $container->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        // Static routes only: the chained redirection and node matchers would query the database.
        $matcher = new UrlMatcher($router->getRouteCollection(), new RequestContext());
        foreach (['/api/cli/token', '/api/cli/token/exchange', '/api/cli/token/rotate', '/api/cli/token/refresh', '/rz-admin/cli/authorize', '/rz-admin/cli/tokens', '/api/admin/me/tokens'] as $path) {
            try {
                $matcher->match($path);
                self::fail(\sprintf('%s must not be routed while the surface is disabled.', $path));
            } catch (ResourceNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
