<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Bulk\AdminBulkActionInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminFacetedListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilter;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminListing;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * `GET /api/admin/listings`: the AdminListingInterface services the actor may read
 * (isGranted()), sorted by key, with the paths of the operations declaring them
 * (AdminListingRegistry::EXTRA_PROPERTY) and their bulk actions.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminListing>
 *
 * @internal
 */
final readonly class AdminListingProvider implements AdminFilteredCollectionProviderInterface
{
    /**
     * @param iterable<AdminBulkActionInterface> $actions
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminPagination $pagination,
        private ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        #[AutowireIterator(AdminBulkActionInterface::class)]
        private iterable $actions,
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
        $paths = $this->paths();
        $bulkActions = [];
        foreach ($this->actions as $action) {
            $key = AdminListingRegistry::key($action::getResourceClass(), $action::getOperation());
            $bulkActions[$key] = [...$bulkActions[$key] ?? [], ...$action::getNames()];
        }

        return $this->pagination->paginateArray(
            array_values(array_filter($this->listings->all(), fn (AdminListingInterface $listing) => $listing->isGranted($actor))),
            function (AdminListingInterface $listing) use ($user, $paths, $bulkActions) {
                $key = AdminListingRegistry::key($listing::getResourceClass(), $listing::getOperation());
                $bulkPath = $paths[$key]['bulk'] ?? null;

                return new AdminListing(
                    $user,
                    $key,
                    $listing::getResourceClass(),
                    $listing::getOperation(),
                    $listing->getLabel(),
                    $listing->getDescription(),
                    array_map(fn (AdminListingFilter $filter) => $filter->toArray(), $listing->getFilters()),
                    $listing instanceof AdminFacetedListingInterface ? $listing->getFacets() : [],
                    $paths[$key]['collection'] ?? null,
                    $bulkPath,
                    // Actions without a bulk operation cannot be run.
                    null === $bulkPath ? [] : $bulkActions[$key] ?? [],
                );
            },
            $operation,
            $context,
        );
    }

    /**
     * Paths of the operations declaring a listing, by listing key: its collection (GetCollection) and its bulk
     * actions (processed by AdminBulkProcessor), the first one declared of each.
     *
     * @return array<string, array{collection?: string, bulk?: string}>
     */
    private function paths(): array
    {
        $paths = [];
        foreach ($this->resourceNameCollectionFactory->create() as $resourceClass) {
            foreach ($this->resourceMetadataCollectionFactory->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $declared = AdminListingRegistry::declared($operation);
                    $kind = match (true) {
                        $operation instanceof GetCollection => 'collection',
                        AdminBulkProcessor::class === $operation->getProcessor() => 'bulk',
                        default => null,
                    };
                    $uriTemplate = $operation->getUriTemplate();
                    if (null === $declared || null === $kind || null === $uriTemplate) {
                        continue;
                    }
                    // API Platform routes are served under /api, as the admin firewall requires (AdminFirewallGuardPass);
                    // a route prefix is part of the path, as AdminConventionsResourceMetadataCollectionFactory checks it.
                    $paths[AdminListingRegistry::key(...$declared)][$kind] ??= '/api'.str_replace('{._format}', '', ($operation->getRoutePrefix() ?? '').$uriTemplate);
                }
            }
        }

        return $paths;
    }
}
