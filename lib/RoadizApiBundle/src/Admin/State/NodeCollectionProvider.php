<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeTreeLoader;
use RZ\Roadiz\ApiBundle\Admin\Node\NodeAddresses;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `GET /api/admin/nodes`: one page of the node listing declared by the operation (see
 * NodeListing), for the actor of the request. `with[]=tags` lists the tags of each node, as the item does.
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
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNode>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $filters = $context['filters'] ?? [];
        $with = AdminQueryFilters::strings($filters, 'with') ?? [];
        if ([] !== $unknown = array_diff($with, ['tags'])) {
            throw new BadRequestHttpException(\sprintf('Unknown "with" value "%s", expected tags.', implode('", "', $unknown)));
        }
        $withTags = [] !== $with;

        $page = $this->collection->provide($operation, $context, function (object|array $node): Node {
            \assert($node instanceof Node);

            return $node;
        });
        $nodes = iterator_to_array($page, false);
        $ids = AdminNodeTreeLoader::ids($nodes);
        $addresses = $this->nodeAddresses->forNodes($nodes);
        $states = $this->normalizer->translationStates($ids);
        if ($withTags) {
            $this->nodeRepository->loadTags($ids);
        }
        // Checked by the listing.
        $locale = AdminQueryFilters::string($filters, 'locale');

        // ponytail: node-sources are lazy-loaded per node (one query per member); fetch-join them if
        // collections get slow.
        return new TraversablePaginator(
            new \ArrayIterator(array_map(
                fn (Node $node) => $this->normalizer->toResource(
                    $node,
                    false,
                    locale: $locale,
                    addresses: $addresses[(int) $node->getId()],
                    translationState: $states[(int) $node->getId()] ?? null,
                    withTags: $withTags,
                ),
                $nodes,
            )),
            $page->getCurrentPage(),
            $page->getItemsPerPage(),
            $page->getTotalItems(),
        );
    }
}
