<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An administration listing the current user may read (`GET /api/admin/listings`), see
 * AdminListingInterface.
 *
 * @internal
 */
final readonly class AdminListing implements AdminResourceInterface
{
    /**
     * @param list<array{name: string, type: string, description: string, required: bool, values: list<string>}> $filters     see AdminListingFilter
     * @param list<string>                                                                                       $facets
     * @param list<string>                                                                                       $bulkActions
     */
    public function __construct(
        private User $user,
        /** `resourceClass`, followed by `::operation` for a variant. */
        #[ApiProperty(identifier: true)]
        public string $key,
        /** Listed entity class (or interface). */
        public string $resourceClass,
        /** Variant of the listing, null for the main collection of the class. */
        public ?string $operation,
        public string $label,
        public string $description,
        /** Accepted query parameters (`name`, `type`, `description`, `required`, `values`), pagination excepted. */
        public array $filters,
        /** Facets counted by `/api/admin/listings/{key}/facets`, empty when the listing has none. */
        public array $facets = [],
        /** Path of the collection served by the listing (URI template, e.g. `/api/admin/custom_forms/{id}/answers`), null without one. */
        public ?string $collectionPath = null,
        /** Path of the bulk actions on the listing items (URI template ending with `{action}`), null without one. */
        public ?string $bulkPath = null,
        /** Names of the bulk actions accepted by `bulkPath`, empty without one. */
        public array $bulkActions = [],
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
