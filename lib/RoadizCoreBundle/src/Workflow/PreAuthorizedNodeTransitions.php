<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Workflow;

use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Node transitions already authorized for an explicit actor, while they are applied.
 *
 * Symfony Workflow does not pass any context to guard events, so NodeTransitionApplier
 * votes the transition attributes itself, then marks the (node object, transition) pair here:
 * NodeStatusGuardListener skips its own role checks for that pair only, never the locked node guard.
 * A mark only lives during run() (the node object is alive, its object id cannot be reused), and
 * reset() clears any leftover between two requests of a worker. Unpersisted nodes are supported.
 */
final class PreAuthorizedNodeTransitions implements ResetInterface
{
    /** @var array<string, true> */
    private array $marks = [];

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(Node $node, string $transition, callable $callback): mixed
    {
        $key = $this->key($node, $transition);
        if (isset($this->marks[$key])) {
            return $callback();
        }

        $this->marks[$key] = true;
        try {
            return $callback();
        } finally {
            unset($this->marks[$key]);
        }
    }

    public function isPreAuthorized(Node $node, string $transition): bool
    {
        return isset($this->marks[$this->key($node, $transition)]);
    }

    #[\Override]
    public function reset(): void
    {
        $this->marks = [];
    }

    private function key(Node $node, string $transition): string
    {
        return spl_object_id($node).'|'.$transition;
    }
}
