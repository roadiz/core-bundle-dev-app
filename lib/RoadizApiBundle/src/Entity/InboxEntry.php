<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * One episode of an inbox producer (InboxProducerInterface) for one user: a type, a reference to
 * its source entity (`sourceClass` + `sourceId`), a count, a priority and dates. Never item data:
 * label and link are computed by the producer when the entry is read.
 *
 * `open` is true while the entry is open and null once resolved: the unique key allows at most one
 * open entry per user, type and source (several NULL are allowed).
 */
#[ORM\Entity(repositoryClass: InboxEntryRepository::class),
    ORM\Table(name: 'api_inbox_entries'),
    ORM\UniqueConstraint(name: 'uniq_api_inbox_entries_open', columns: ['user_id', 'type', 'source_class', 'source_id', 'is_open']),
    ORM\Index(name: 'idx_api_inbox_entries_unread', columns: ['user_id', 'archived_at', 'read_at']),
    ORM\Index(name: 'idx_api_inbox_entries_source', columns: ['source_class', 'source_id'])]
class InboxEntry
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(name: 'is_open', type: Types::BOOLEAN, nullable: true)]
    private ?bool $open = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $raisedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class),
            ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $type,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $sourceClass,
        #[ORM\Column(type: Types::STRING, length: 36)]
        private string $sourceId,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $count,
        #[ORM\Column(type: Types::STRING, length: 8, enumType: InboxPriority::class, options: ['default' => 'normal'])]
        private InboxPriority $priority = InboxPriority::NORMAL,
    ) {
        $this->raisedAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * FQCN of the source entity, as declared by the producer when the entry was raised.
     */
    public function getSourceClass(): string
    {
        return $this->sourceClass;
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function getCount(): ?int
    {
        return $this->count;
    }

    public function getPriority(): InboxPriority
    {
        return $this->priority;
    }

    public function isOpen(): bool
    {
        return true === $this->open;
    }

    public function getRaisedAt(): \DateTimeImmutable
    {
        return $this->raisedAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function update(?int $count): void
    {
        $this->count = $count;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * Opens a resolved entry again, with the source's current priority; an archived entry comes
     * back to the inbox, its read state is kept.
     */
    public function reopen(?int $count, InboxPriority $priority): void
    {
        $this->open = true;
        $this->resolvedAt = null;
        $this->archivedAt = null;
        $this->priority = $priority;
        $this->update($count);
    }

    public function resolve(): void
    {
        $this->open = null;
        $this->resolvedAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function markRead(): void
    {
        $this->readAt ??= new \DateTimeImmutable();
    }

    public function markUnread(): void
    {
        $this->readAt = null;
    }

    public function archive(): void
    {
        $this->archivedAt ??= new \DateTimeImmutable();
    }
}
