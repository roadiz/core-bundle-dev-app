<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;

/**
 * Resource classes without the admin-only ones: those implementing AdminResourceInterface whose
 * every resource is left out of the Hydra documentation (AdminConventionsResourceMetadataCollectionFactory
 * hides a resource whose operations are all admin ones).
 *
 * Given to API Platform's JSON-LD context action and to the entrypoint context of its context
 * builder (AdminJsonLdContextPass): anonymous `GET /api/contexts/{shortName}` answers 404 for an
 * admin resource, and `/api/contexts/Entrypoint` does not list it. Routing, metadata and
 * serialization keep the full collection.
 *
 * @internal
 */
final readonly class PublicResourceNameCollectionFactory implements ResourceNameCollectionFactoryInterface
{
    public function __construct(
        private ResourceNameCollectionFactoryInterface $decorated,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
    ) {
    }

    #[\Override]
    public function create(): ResourceNameCollection
    {
        $classes = [];
        foreach ($this->decorated->create() as $class) {
            if (!$this->isAdminOnly($class)) {
                $classes[] = $class;
            }
        }

        return new ResourceNameCollection($classes);
    }

    private function isAdminOnly(string $class): bool
    {
        if (!is_a($class, AdminResourceInterface::class, true)) {
            return false;
        }
        foreach ($this->resourceMetadataCollectionFactory->create($class) as $resource) {
            if (true !== $resource->getHideHydraOperation()) {
                return false;
            }
        }

        return true;
    }
}
