<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminFacetedListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilter;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminListing;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * `GET /api/admin/listings`: the AdminListingInterface services the actor may read
 * (isGranted()), sorted by key.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminListing>
 */
final readonly class AdminListingProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminListing>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $actor = $this->adminAuthentication->getActor();

        return $this->pagination->paginateArray(
            array_values(array_filter($this->listings->all(), fn (AdminListingInterface $listing) => $listing->isGranted($actor))),
            fn (AdminListingInterface $listing) => new AdminListing(
                $user,
                AdminListingRegistry::key($listing::getResourceClass(), $listing::getOperation()),
                $listing::getResourceClass(),
                $listing::getOperation(),
                $listing->getLabel(),
                $listing->getDescription(),
                array_map(fn (AdminListingFilter $filter) => $filter->toArray(), $listing->getFilters()),
                $listing instanceof AdminFacetedListingInterface ? $listing->getFacets() : [],
            ),
            $operation,
            $context,
        );
    }
}
