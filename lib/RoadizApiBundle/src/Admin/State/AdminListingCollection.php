<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Serves an admin collection from the listing its operation declares
 * (`extraProperties.roadiz_api.listing`), for the actor of the request: 403 unless the listing
 * isGranted(), then one page of its items mapped to admin resources.
 *
 * @internal
 */
final readonly class AdminListingCollection
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @template T of object
     *
     * @param callable(object|array<string, mixed>): T $map maps a listed item to its admin resource
     *
     * @return TraversablePaginator<T>
     */
    public function provide(Operation $operation, array $context, callable $map): TraversablePaginator
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $actor = $this->adminAuthentication->getActor();
        $listing = $this->listings->forOperation($operation);
        if (!$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to this listing.');
        }
        $filters = $context['filters'] ?? [];

        return $this->pagination->paginate(function (int $offset, int $limit) use ($listing, $actor, $filters, $map): array {
            [$items, $total] = $listing->page($actor, $filters, $offset, $limit);

            return [array_map($map, $items), $total];
        }, $operation, $context);
    }
}
