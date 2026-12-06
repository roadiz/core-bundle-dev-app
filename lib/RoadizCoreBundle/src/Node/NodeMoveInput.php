<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;

/**
 * Where to move a node: under $parent (null for the root), just before $before or just after $after
 * (siblings under $parent), else at $position, else at its current position.
 */
final readonly class NodeMoveInput
{
    public function __construct(
        public ?Node $parent = null,
        public ?float $position = null,
        public ?Node $after = null,
        public ?Node $before = null,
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
     * @return list<'after'|'before'> the sibling references that are $node itself or not children of $parent
     */
    public function invalidSiblings(?Node $node = null): array
    {
        $invalid = [];
        foreach (['after' => $this->after, 'before' => $this->before] as $field => $sibling) {
            if (null !== $sibling && ($sibling === $node || $sibling->getParent() !== $this->parent)) {
                $invalid[] = $field;
            }
        }

        return $invalid;
    }
}
