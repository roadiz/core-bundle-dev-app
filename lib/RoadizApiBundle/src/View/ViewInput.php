<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\View;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Definition of a saved view (`POST /api/admin/views`, `PUT /api/admin/views/{id}`), checked by ViewManager.
 *
 * @internal
 */
final readonly class ViewInput
{
    /**
     * @param array<mixed>      $filters query parameters of the listing (`{"status": ["draft"], "order": {"id": "desc"}}`)
     * @param array<mixed>|null $display opaque JSON object of administration clients (columns, grouping, mode…)
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)]
        public string $name,
        /** Listing resource class, see `/api/admin/listings`. */
        #[Assert\NotBlank, Assert\Length(max: 255)]
        public string $resourceClass,
        /** Listing variant, null for the main collection of the resource class. */
        #[Assert\Length(max: 64)]
        public ?string $operation = null,
        public array $filters = [],
        /** Shared with every user who may read the listing (ROLE_ACCESS_SHARED_VIEWS). */
        public bool $shared = false,
        #[Assert\Length(max: 2000)]
        public ?string $description = null,
        public ?array $display = null,
    ) {
    }
}
