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
}
