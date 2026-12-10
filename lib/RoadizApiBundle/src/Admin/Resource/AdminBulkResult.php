<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Outcome of a bulk action (`POST /api/admin/{listing}/bulk/{action}`), run or dry run.
 */
final readonly class AdminBulkResult implements AdminResourceInterface
{
    /**
     * @param list<int|string>                             $refusedIds
     * @param array<string, array{from: mixed, to: mixed}> $changes
     * @param list<string>                                 $warnings
     */
    public function __construct(
        private User $user,
        #[ApiProperty(identifier: true)]
        public string $action,
        /** Whether nothing was written (`?dryRun=1`). */
        public bool $dryRun,
        /** Selected items: distinct requested ids, or items of the listing matching the filters. */
        public int $matched,
        /** Selected items the action was granted on, changed unless dry run (items it would not change included). */
        public int $accepted,
        /** Selected items left unchanged: missing, unreadable or refused. */
        public int $refused,
        /** Ids of the refused items the user may read; missing and unreadable items are only counted. */
        public array $refusedIds,
        /** Changes of the accepted items, by property path (`nodes/12/status`: `{from, to}`). */
        public array $changes,
        /** Non-blocking warnings. */
        public array $warnings,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
