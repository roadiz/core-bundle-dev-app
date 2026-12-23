<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\NodeAddresses;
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
        private NodeAddresses $nodeAddresses,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNode>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $page = $this->collection->provide($operation, $context, function (object|array $node): Node {
            \assert($node instanceof Node);

            return $node;
        });
        $nodes = iterator_to_array($page, false);
        $addresses = $this->nodeAddresses->forNodes($nodes);

        // ponytail: node-sources are lazy-loaded per node (one query per member); fetch-join them if
        // collections get slow.
        return new TraversablePaginator(
            new \ArrayIterator(array_map(
                fn (Node $node) => $this->normalizer->toResource($node, false, addresses: $addresses[(int) $node->getId()]),
                $nodes,
            )),
            $page->getCurrentPage(),
            $page->getItemsPerPage(),
            $page->getTotalItems(),
        );
    }
}
