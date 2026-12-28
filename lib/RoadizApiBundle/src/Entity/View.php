<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * A saved view: the filters of an administration listing, identified by its resource class (FQCN, only used as a
 * registry key, never instantiated) and operation (variant short name, null for the main collection).
 *
 * Personal (its owner only) or shared with every user who may read the listing. Always evaluated with the rights of
 * its reader. When its owner is deleted, a shared view is kept without owner; a personal one is purged
 * (`api:views:purge`).
 */
#[ORM\Entity(repositoryClass: ViewRepository::class),
    ORM\Table(name: 'api_views'),
    ORM\Index(columns: ['resource_class', 'operation'], name: 'idx_api_views_resource'),
    ORM\Index(columns: ['shared', 'resource_class'], name: 'idx_api_views_shared')]
class View
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $name = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $resourceClass = '';

    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $operation = null;

    /**
     * @var array<string, string|array<string>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $filters = [];

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $display = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $shared = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class),
            ORM\JoinColumn(name: 'owner_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $owner,
    ) {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return string listing resource class, as stored (the class may no longer exist)
     */
    public function getResourceClass(): string
    {
        return $this->resourceClass;
    }

    public function getOperation(): ?string
    {
        return $this->operation;
    }

    /**
     * @return array<string, string|array<string>> query parameters of the listing
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * @return array<string, mixed>|null opaque display settings of administration clients
     */
    public function getDisplay(): ?array
    {
        return $this->display;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param array<string, string|array<string>> $filters
     * @param array<string, mixed>|null           $display
     */
    public function define(
        string $name,
        ?string $description,
        string $resourceClass,
        ?string $operation,
        array $filters,
        bool $shared,
        ?array $display,
    ): void {
        $this->name = $name;
        $this->description = $description;
        $this->resourceClass = $resourceClass;
        $this->operation = $operation;
        $this->filters = $filters;
        $this->shared = $shared;
        $this->display = $display;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
