<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Administration search (`GET /api/admin/search`), one group per search contributor, limited to
 * what the current user may read.
 *
 * @internal
 */
final readonly class AdminSearch implements AdminResourceInterface
{
    /**
     * @param list<array{key: string, label: string, total: int|null, items: list<array<string, mixed>>, next: string|null, error?: string}> $groups
     */
    public function __construct(
        private User $user,
        /** Searched text. */
        public string $search,
        /**
         * Search groups: `total` readable matching items, the first `items` (at most
         * `itemsPerPage`) and the `next` page of the group, if any.
         */
        public array $groups,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
