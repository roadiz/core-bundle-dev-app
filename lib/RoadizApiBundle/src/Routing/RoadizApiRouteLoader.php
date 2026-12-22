<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Routing;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\RouteCollection;

/**
 * Imported by the project routing with `type: roadiz_api`. Returns an empty collection
 * while the administration surface is disabled, so no `/api/admin` or `/api/cli` route exists.
 *
 * @internal
 */
final class RoadizApiRouteLoader extends Loader
{
    public const string TYPE = 'roadiz_api';

    public function __construct(
        private readonly bool $adminEnabled,
    ) {
        parent::__construct();
    }

    #[\Override]
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->adminEnabled) {
            $imported = $this->import('@RoadizApiBundle/config/routes.yaml', 'yaml');
            if (!$imported instanceof RouteCollection) {
                throw new \LogicException('RoadizApiBundle routes must load as a RouteCollection.');
            }
            $routes->addCollection($imported);
        }
        // Rebuild the routing cache when the switch changes, not only when routing files do.
        $routes->addResource(new ContainerParametersResource(['roadiz_api.admin.enabled' => $this->adminEnabled]));

        return $routes;
    }

    #[\Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return self::TYPE === $type;
    }
}
