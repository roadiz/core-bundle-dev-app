<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminFacetedListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminListingFacets;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/admin/listings/{key}/facets?facets[]=…&{filters}`: readable items of a faceted listing
 * counted by value, with the listing filters. An unknown or unfaceted listing is a 404, a listing
 * the actor may not read a 403 (as its collection), an unknown or refused facet a 400.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminListingFacets>
 *
 * @internal
 */
final readonly class AdminListingFacetsProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminListingFacets
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $actor = $this->adminAuthentication->getActor();

        $key = $uriVariables['key'] ?? null;
        $key = \is_string($key) ? $key : '';
        $parts = explode('::', $key, 2);
        $listing = $this->listings->get($parts[0], $parts[1] ?? null);
        if (!$listing instanceof AdminFacetedListingInterface) {
            throw new NotFoundHttpException('Faceted listing not found, see /api/admin/listings.');
        }
        if (!$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to the listing.');
        }

        /** @var array<string, mixed> $filters */
        $filters = $context['filters'] ?? [];
        $names = AdminQueryFilters::strings($filters, 'facets') ?? throw new BadRequestHttpException('"facets" must name at least one facet, e.g. facets[]=status.');
        unset($filters['facets']);

        $facets = $listing->facets($actor, $filters, $names);

        return new AdminListingFacets(
            $user,
            $key,
            array_map(fn (array $facet) => $facet['values'], $facets),
            array_keys(array_filter($facets, fn (array $facet) => $facet['capped'])),
        );
    }
}
