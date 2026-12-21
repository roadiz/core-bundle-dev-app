<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Model;

use RZ\Roadiz\Core\AbstractEntities\LeafInterface;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Where to move a tree item (tag, folder, node): under $parent (null for the root), just before $before or just after
 * $after (siblings under $parent), else at $position, else at its current position.
 *
 * @template T of LeafInterface
 */
final readonly class LeafMoveInput
{
    /**
     * @param T|null $parent
     * @param T|null $after
     * @param T|null $before
     */
    public function __construct(
        public ?LeafInterface $parent = null,
        public ?float $position = null,
        public ?LeafInterface $after = null,
        public ?LeafInterface $before = null,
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
     * Whether $parent is $leaf itself or one of its descendants.
     *
     * @param T $leaf
     */
    public function createsCycle(LeafInterface $leaf): bool
    {
        $visited = [];
        for ($ancestor = $this->parent; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            // An already corrupted parent loop is treated as a cycle instead of looping forever.
            if ($ancestor === $leaf || isset($visited[spl_object_id($ancestor)])) {
                return true;
            }
            $visited[spl_object_id($ancestor)] = true;
        }

        return false;
    }

    /**
     * @param class-string<T> $class
     *
     * @return list<'parent'|'after'|'before'> the references that are not $class items (e.g. a folder to place a tag)
     */
    public function foreignLeaves(string $class): array
    {
        $foreign = [];
        foreach (['parent' => $this->parent, 'after' => $this->after, 'before' => $this->before] as $field => $item) {
            // instanceof, not a class name comparison: subclasses are items too.
            if (null !== $item && !$item instanceof $class) {
                $foreign[] = $field;
            }
        }

        return $foreign;
    }

    /**
     * @param T|null $leaf
     *
     * @return list<'after'|'before'> the sibling references that are $leaf itself (when given) or not children of $parent
     */
    public function invalidSiblings(?LeafInterface $leaf = null): array
    {
        $invalid = [];
        foreach (['after' => $this->after, 'before' => $this->before] as $field => $sibling) {
            if (null !== $sibling && ($sibling === $leaf || $sibling->getParent() !== $this->parent)) {
                $invalid[] = $field;
            }
        }

        return $invalid;
    }

    /**
     * New parent and position of $leaf once moved, by property path ("folders/12/parent"), as CheckResult lists them.
     *
     * @param string $resource first segment of the property paths, e.g. "folders"
     * @param T      $leaf
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function changes(string $resource, LeafInterface $leaf): array
    {
        $id = static fn (?LeafInterface $item): Uuid|int|string|null => $item instanceof PersistableInterface ? $item->getId() : null;
        $changes = [];
        // Parents are compared as objects, not by id: a parent not saved yet, or of another class, is a change too.
        if ($leaf->getParent() !== $this->parent) {
            $changes[sprintf('%s/%s/parent', $resource, $id($leaf))] = ['from' => $id($leaf->getParent()), 'to' => $id($this->parent)];
        }
        $position = $this->resolvePosition($leaf->getPosition());
        if ($position !== $leaf->getPosition()) {
            $changes[sprintf('%s/%s/position', $resource, $id($leaf))] = ['from' => $leaf->getPosition(), 'to' => $position];
        }

        return $changes;
    }
}
