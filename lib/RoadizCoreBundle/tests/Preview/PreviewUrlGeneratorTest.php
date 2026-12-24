<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Preview;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Preview\Exception\NodeSourceNotReachableException;
use RZ\Roadiz\CoreBundle\Preview\PreviewUrlGenerator;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUserProviderInterface;
use RZ\Roadiz\CoreBundle\TwigExtension\JwtExtension;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class PreviewUrlGeneratorTest extends TestCase
{
    /**
     * The custom schemes apply to the objects of any router, which does not know NodeRouter's `canonicalScheme`.
     */
    public function testObjectOfAStandardRouter(): void
    {
        $routes = new RouteCollection();
        $routes->add('thing', new Route('/{_locale}/thing'));
        $routes->add('external', new Route('/{_locale}/thing', schemes: ['https'], host: 'other.example.com'));
        $router = new UrlGenerator($routes, new RequestContext(host: 'cms.example.com'));

        foreach ([
            ['thing', null, null, 'http://cms.example.com/fr/thing?'],
            ['thing', '', '', 'http://cms.example.com/fr/thing?'],
            ['thing', 'https://www.example.com', null, 'https://www.example.com/fr/thing?'],
            ['thing', 'https://www.example.com', 'https://preview.example.com/', 'https://preview.example.com/fr/thing?'],
            ['external', 'https://www.example.com', null, 'https://other.example.com/fr/thing?'],
        ] as [$route, $publicScheme, $previewScheme, $expected]) {
            $previewUrl = $this->generator($router, $publicScheme, $previewScheme)->generate(new \stdClass(), 'fr', $route);
            self::assertStringStartsWith($expected, $previewUrl->url);
            self::assertStringContainsString('_preview=1', $previewUrl->url);
            self::assertStringContainsString('token=jwt', $previewUrl->url);
            self::assertStringNotContainsString('canonicalScheme', $previewUrl->url);
            self::assertTrue($previewUrl->signed);
        }
    }

    /**
     * Symfony generates `//host/path` for another host under the scheme of the request.
     */
    public function testRouteBoundToAnotherHostIsAbsolute(): void
    {
        $routes = new RouteCollection();
        $routes->add('external', new Route('/thing', host: 'other.example.com'));

        foreach (['https', 'http'] as $scheme) {
            $router = new UrlGenerator($routes, new RequestContext(host: 'cms.example.com', scheme: $scheme));
            $url = $this->generator($router, 'https://www.example.com')->generate(new \stdClass(), routeName: 'external')->url;
            self::assertStringStartsWith($scheme.'://other.example.com/thing?', $url);
        }
    }

    public function testObjectWithoutUrlIsNotReachable(): void
    {
        foreach ([new RouteNotFoundException(), new MissingMandatoryParametersException('thing', ['slug']), new InvalidParameterException()] as $exception) {
            $router = $this->createMock(UrlGeneratorInterface::class);
            $router->method('generate')->willThrowException($exception);
            try {
                $this->generator($router)->generate(new \stdClass());
                self::fail('Not reachable.');
            } catch (NodeSourceNotReachableException $notReachable) {
                self::assertSame($exception, $notReachable->getPrevious());
            }
        }
    }

    private function generator(UrlGeneratorInterface $router, ?string $publicScheme = null, ?string $previewScheme = null): PreviewUrlGenerator
    {
        $tokenManager = $this->createMock(JWTTokenManagerInterface::class);
        $tokenManager->method('create')->willReturn('jwt');
        $tokenManager->method('parse')->willReturn([]);

        return new PreviewUrlGenerator(
            $router,
            new JwtExtension($tokenManager, new NullLogger(), $this->createMock(PreviewUserProviderInterface::class)),
            $tokenManager,
            $publicScheme,
            $previewScheme,
        );
    }
}
