<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Folder;

use RZ\Roadiz\CoreBundle\Entity\Folder;

/**
 * Where to move a folder: under $parent (null for the root), just before $before or just after $after
 * (siblings under $parent), else at $position, else at its current position.
 */
final readonly class FolderMoveInput
{
    public function __construct(
        public ?Folder $parent = null,
        public ?float $position = null,
        public ?Folder $after = null,
        public ?Folder $before = null,
    ) {
    }

    public function resolvePosition(float $currentPosition): float
    {
        return match (true) {
            null !== $this->before => $this->before->getPosition() - 0.5,
            null !== $this->after => $this->after->getPosition() + 0.5,
            default => $this->position ?? $currentPosition,
        };
    }

    /**
     * @return list<'after'|'before'> the sibling references that are $folder itself or not children of $parent
     */
    public function invalidSiblings(Folder $folder): array
    {
        $invalid = [];
        foreach (['after' => $this->after, 'before' => $this->before] as $field => $sibling) {
            if (null !== $sibling && ($sibling === $folder || $sibling->getParent() !== $this->parent)) {
                $invalid[] = $field;
            }
        }

        return $invalid;
    }
}
