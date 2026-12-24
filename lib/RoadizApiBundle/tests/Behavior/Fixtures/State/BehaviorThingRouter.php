<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * Public URLs of BehaviorThing and BehaviorGadget, `/{locale}/things/{title}`, under its own route name: in English only (another locale is
 * refused), and never without title.
 */
final class BehaviorThingRouter implements RouterInterface
{
    public const string ROUTE_NAME = 'test_behavior_thing_object';

    private RequestContext $context;

    public function __construct()
    {
        $this->context = new RequestContext();
    }

    #[\Override]
    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    #[\Override]
    public function getContext(): RequestContext
    {
        return $this->context;
    }

    #[\Override]
    public function getRouteCollection(): RouteCollection
    {
        return new RouteCollection();
    }

    #[\Override]
    public function match(string $pathinfo): array
    {
        throw new ResourceNotFoundException();
    }

    #[\Override]
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        $thing = $parameters[RouteObjectInterface::ROUTE_OBJECT] ?? null;
        if (self::ROUTE_NAME !== $name || !($thing instanceof BehaviorThing || $thing instanceof BehaviorGadget)) {
            throw new RouteNotFoundException();
        }
        unset($parameters[RouteObjectInterface::ROUTE_OBJECT]);
        $routes = new RouteCollection();
        $routes->add('thing', new Route('/{_locale}/things/{title}', ['_locale' => 'en'], ['_locale' => 'en']));

        return new UrlGenerator($routes, $this->context)->generate(
            'thing',
            [...$parameters, ...array_filter(['title' => $thing->title])],
            $referenceType,
        );
    }
}
