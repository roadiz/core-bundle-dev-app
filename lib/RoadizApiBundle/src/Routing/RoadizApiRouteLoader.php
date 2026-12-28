<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Routing;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\RouteCollection;

/**
 * Imported by the project routing with `type: roadiz_api`. Returns an empty collection
 * while the administration surface is disabled, so no `/api/admin` or `/api/cli` route exists.
 * The login page is only added when RoadizRozierBundle, which has its own one, is not registered.
 *
 * @internal
 */
final class RoadizApiRouteLoader extends Loader
{
    public const string TYPE = 'roadiz_api';

    public function __construct(
        private readonly bool $adminEnabled,
        private readonly bool $standaloneLogin = false,
    ) {
        parent::__construct();
    }

    #[\Override]
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->adminEnabled) {
            $routes->addCollection($this->importRoutes('routes.yaml'));
            if ($this->standaloneLogin) {
                $routes->addCollection($this->importRoutes('routes_login.yaml'));
            }
        }
        // Rebuild the routing cache when the switches change, not only when routing files do.
        $routes->addResource(new ContainerParametersResource([
            'roadiz_api.admin.enabled' => $this->adminEnabled,
            'roadiz_api.standalone_login' => $this->standaloneLogin,
        ]));

        return $routes;
    }

    private function importRoutes(string $file): RouteCollection
    {
        $routes = $this->import('@RoadizApiBundle/config/'.$file, 'yaml');
        if (!$routes instanceof RouteCollection) {
            throw new \LogicException('RoadizApiBundle routes must load as a RouteCollection.');
        }

        return $routes;
    }

    #[\Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return self::TYPE === $type;
    }
}
