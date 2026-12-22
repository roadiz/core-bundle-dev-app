<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Item counts of a listing by value (`GET /api/admin/listings/{key}/facets`), see
 * AdminFacetedListingInterface.
 *
 * @internal
 */
final readonly class AdminListingFacets implements AdminResourceInterface
{
    /**
     * @param array<string, list<array{value: string|int|bool|null, count: int}>> $facets
     * @param list<string>                                                        $capped
     */
    public function __construct(
        private User $user,
        /** Listing key, as in `/api/admin/listings`. */
        #[ApiProperty(identifier: true)]
        public string $key,
        /** Readable items by value of each requested facet, the most frequent first. */
        public array $facets,
        /** Facets holding more values than returned. */
        public array $capped,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
