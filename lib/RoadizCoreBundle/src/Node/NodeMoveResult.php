<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;

/**
 * Outcome of NodeMoverService::moveAndReport().
 */
final readonly class NodeMoveResult
{
    /**
     * @param array<string, string> $previousPaths node-source paths before the move, by locale, as NodePathChangedEvent
     *                                             carried them (empty when no event was dispatched)
     */
    public function __construct(
        public Node $node,
        public array $previousPaths,
    ) {
    }
}
