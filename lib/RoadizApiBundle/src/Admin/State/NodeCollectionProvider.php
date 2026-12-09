<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * `GET /api/admin/nodes`: one page of the node listing declared by the operation (see
 * NodeListing), for the actor of the request.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminNode>
 */
final readonly class NodeCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminNodeNormalizer $normalizer,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNode>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $actor = $this->adminAuthentication->getActor();
        $listing = $this->listings->forOperation($operation);
        if (!$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to this listing.');
        }
        $filters = $context['filters'] ?? [];

        return $this->pagination->paginate(function (int $offset, int $limit) use ($listing, $actor, $filters): array {
            [$nodes, $total] = $listing->page($actor, $filters, $offset, $limit);

            return [array_map($this->toResource(...), $nodes), $total];
        }, $operation, $context);
    }

    // ponytail: node-sources are lazy-loaded per node (one query per member); fetch-join them if
    // collections get slow.
    private function toResource(object $node): AdminNode
    {
        \assert($node instanceof Node);

        return $this->normalizer->toResource($node, false);
    }
}
