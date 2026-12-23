<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Attributes\Webhook;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;

/**
 * Metadata of the administration documentation: only the admin operations, with the `openapi` they declare
 * (AdminConventionsResourceMetadataCollectionFactory hides them from the public documentation). The `description` of
 * an operation is documented unless its `openapi` has one.
 *
 * Only given to the OpenAPI factory of AdminDocumentationController, never to routing nor to the public documentation.
 *
 * @internal
 */
final readonly class AdminDocumentationResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
    ) {
    }

    #[\Override]
    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resources = [];
        foreach ($this->decorated->create($resourceClass) as $resource) {
            $operations = [];
            foreach ($resource->getOperations() ?? [] as $name => $operation) {
                if ($operation instanceof HttpOperation && true === ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)) {
                    $operations[$name] = $this->document($operation);
                }
            }
            $resources[] = $resource->withOperations(new Operations($operations));
        }

        return new ResourceMetadataCollection($resourceClass, $resources);
    }

    private function document(HttpOperation $operation): HttpOperation
    {
        if ($operation->getOpenapi() instanceof Webhook) {
            return $operation;
        }
        $openapi = $operation->getExtraProperties()[AdminConventionsResourceMetadataCollectionFactory::OPENAPI] ?? null;
        if (false === $openapi) {
            return $operation;
        }
        $openapi = $openapi instanceof OpenApiOperation ? $openapi : new OpenApiOperation();
        if (null === $openapi->getDescription() && null !== $operation->getDescription()) {
            $openapi = $openapi->withDescription($operation->getDescription());
        }

        return $operation->withOpenapi($openapi);
    }
}
