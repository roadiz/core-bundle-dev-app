<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Where an entity is used (`/api/admin/{resource}/{id}/usage`), one group per usage contributor,
 * limited to what the user may read.
 */
final readonly class AdminUsage implements AdminResourceInterface
{
    /**
     * @param list<array{key: string, label: string, total: int, items: list<array<string, mixed>>, next: string|null}> $groups
     */
    public function __construct(
        private object $subject,
        /** Id of the used entity. */
        public int|string $id,
        /**
         * Usage groups: `total` readable items, the first `items` (at most `itemsPerPage`) and
         * the `next` page of the group, if any.
         */
        public array $groups,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->subject;
    }
}
