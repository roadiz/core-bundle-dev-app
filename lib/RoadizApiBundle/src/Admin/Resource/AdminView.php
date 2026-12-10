<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\View;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A saved view of an administration listing (`/api/admin/views`). `count` and `status` are evaluated for the
 * current user by `GET /api/admin/views/{id}` only (null elsewhere).
 */
final readonly class AdminView implements AdminResourceInterface
{
    public const string STATUS_AVAILABLE = 'available';
    public const string STATUS_UNAVAILABLE = 'unavailable';

    /**
     * @param \ArrayObject<string, string|array<string>> $filters
     * @param \ArrayObject<string, mixed>|null           $display
     */
    public function __construct(
        private View $entity,
        public int $id,
        public string $name,
        public ?string $description,
        public string $resourceClass,
        public ?string $operation,
        /** Query parameters of the listing. */
        public \ArrayObject $filters,
        /** Display settings of administration clients, opaque. */
        public ?\ArrayObject $display,
        public bool $shared,
        /** Whether the current user owns the view. */
        public bool $mine,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        /** `available`, or `unavailable` when the listing is no longer registered, not granted, or refuses the filters for the current user. */
        public ?string $status = null,
        /** Number of items of the listing the current user may read, null when unavailable. */
        public ?int $count = null,
    ) {
    }

    public static function fromEntity(View $view, int $userId, ?string $status = null, ?int $count = null): self
    {
        $display = $view->getDisplay();

        return new self(
            $view,
            $view->getId() ?? throw new \LogicException('Only persisted views are exposed.'),
            $view->getName(),
            $view->getDescription(),
            $view->getResourceClass(),
            $view->getOperation(),
            new \ArrayObject($view->getFilters()),
            null !== $display ? new \ArrayObject($display) : null,
            $view->isShared(),
            $view->getOwner()?->getId() === $userId,
            $view->getCreatedAt(),
            $view->getUpdatedAt(),
            $status,
            $count,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): View
    {
        return $this->entity;
    }
}
