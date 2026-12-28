<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Changes of a record by an author during a day (`GET /api/admin/activity`), see ActivityListing.
 *
 * @internal
 */
final readonly class AdminActivity implements AdminResourceInterface
{
    public function __construct(
        private Log $lastLog,
        /** Id of the last log entry of the group: it changes with the next entry. */
        public int $id,
        /** Day of the entries, `YYYY-MM-DD` (server time zone). */
        public string $day,
        /** Author, null for the entries written without user (command line, public form…). */
        public int|string|null $userId,
        public ?string $username,
        /**
         * Class of the changed record, null for the entries about no entity (logins…). Nodes, node-sources and blocks
         * are brought back to the page holding them: always a `Node`, unless the node was deleted.
         */
        public ?string $entityClass,
        public ?string $entityId,
        /** Title of the node (default translation first), else the title logged with the last entry, null when unknown. */
        public ?string $label,
        /** Locale of `label` when it is the title of a node-source, else null. */
        public ?string $labelLocale,
        /** Number of log entries. */
        public int $entries,
        /** Number of distinct nodes below the page (blocks) among the changes. */
        public int $blocks,
        public \DateTimeImmutable $firstAt,
        public \DateTimeImmutable $lastAt,
        /** Message of the last entry. */
        public string $lastMessage,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Log
    {
        return $this->lastLog;
    }
}
