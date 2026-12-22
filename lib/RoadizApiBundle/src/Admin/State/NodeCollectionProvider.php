<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\CoreBundle\Entity\Node;

/**
 * `GET /api/admin/nodes`: one page of the node listing declared by the operation (see
 * NodeListing), for the actor of the request.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminNode>
 *
 * @internal
 */
final readonly class NodeCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminListingCollection $collection,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNode>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        return $this->collection->provide($operation, $context, $this->toResource(...));
    }

    // ponytail: node-sources are lazy-loaded per node (one query per member); fetch-join them if
    // collections get slow.
    private function toResource(object|array $node): AdminNode
    {
        \assert($node instanceof Node);

        return $this->normalizer->toResource($node, false);
    }
}
