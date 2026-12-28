<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxEntryDescription;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An inbox entry of the current user (`/api/admin/me/inbox`). Label and link are computed by
 * its producer for the reader: the entry itself holds no item data.
 *
 * @internal
 */
final readonly class AdminInboxEntry implements AdminResourceInterface
{
    public function __construct(
        private InboxEntry $entity,
        public int $id,
        /** Entry type, declared by its producer (`signal`, `assignment`…). */
        public string $type,
        /** Identifier of the source of the entry, unique for its type. */
        public string $sourceId,
        public string $label,
        /** API path of the source. */
        public ?string $href,
        /** Last count of the producer, when it counts items. */
        public ?int $count,
        /** `low`, `normal` or `high`, copied from the source when the entry was opened. */
        public string $priority,
        public \DateTimeImmutable $raisedAt,
        public \DateTimeImmutable $updatedAt,
        /** Null while the entry is open. */
        public ?\DateTimeImmutable $resolvedAt,
        /** Null while the entry is unread. */
        public ?\DateTimeImmutable $readAt,
        public ?\DateTimeImmutable $archivedAt,
    ) {
    }

    public static function fromEntity(InboxEntry $entry, InboxEntryDescription $description): self
    {
        return new self(
            $entry,
            $entry->getId() ?? throw new \LogicException('Only persisted inbox entries are exposed.'),
            $entry->getType(),
            $entry->getSourceId(),
            $description->label,
            $description->href,
            $entry->getCount(),
            $entry->getPriority()->value,
            $entry->getRaisedAt(),
            $entry->getUpdatedAt(),
            $entry->getResolvedAt(),
            $entry->getReadAt(),
            $entry->getArchivedAt(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): InboxEntry
    {
        return $this->entity;
    }
}
