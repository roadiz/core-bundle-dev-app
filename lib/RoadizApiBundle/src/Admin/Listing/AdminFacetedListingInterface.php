<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * An administration listing that also counts its items by value (facets), served by
 * `GET /api/admin/listings/{key}/facets`.
 *
 * Security contract: as count(), facets() only counts the items the actor may read, with the same
 * filters and chroot, in the query. An unknown facet and a facet the actor may not read are the
 * same 400 (BadRequestHttpException): the error reveals nothing.
 *
 * @experimental the contract may still change
 */
interface AdminFacetedListingInterface extends AdminListingInterface
{
    /** Maximum number of values of a facet, the most frequent first. */
    public const int MAX_FACET_VALUES = 50;

    /**
     * Accepted facet names, a placeholder such as `fields.{field}` standing for a family.
     *
     * @return list<string>
     */
    public function getFacets(): array;

    /**
     * Number of readable items by value of each facet, the most frequent first (then by value), at
     * most MAX_FACET_VALUES values, `capped` when there are more. Same errors as count().
     *
     * @param array<string, mixed>   $filters query parameters, as count()
     * @param non-empty-list<string> $names
     *
     * @return array<string, array{values: list<array{value: string|int|bool|null, count: int}>, capped: bool}> by name
     */
    public function facets(Actor $actor, array $filters, array $names): array;
}
