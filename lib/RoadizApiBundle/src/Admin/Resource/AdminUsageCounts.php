<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Usage counts of many entities (`/api/admin/{resource}/usage_counts?id[]=`), for listings: the
 * `total` of each usage group, as `/usage` computes it.
 */
final readonly class AdminUsageCounts implements AdminResourceInterface
{
    /**
     * @param \ArrayObject<string, array{groups: \ArrayObject<string, int|null>, total: int|null}> $items
     */
    public function __construct(
        private User $user,
        /**
         * Counts by entity id, for the requested entities the user may read: `groups` holds the
         * readable items of each usage group by key (null for a group too large to compute),
         * `total` their sum (null when a group is null).
         */
        public \ArrayObject $items,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
