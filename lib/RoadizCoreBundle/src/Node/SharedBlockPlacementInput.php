<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;

/**
 * Which shared block to place under a parent node, and how.
 *
 * $block null is an unknown shared block, refused as one the actor may not reference.
 * $placement puts the new node among the children of the parent, last by default.
 * $title is the title of the placement in each translation, by default those of the shared block.
 * $locales are the translations of the placement, all those the parent and the shared block have in common by default.
 * $nodeType is the node-type of the placement, only needed when several ones accept the shared block under the parent.
 */
final readonly class SharedBlockPlacementInput
{
    /**
     * @param list<string>|null $locales
     */
    public function __construct(
        public ?Node $block,
        public ?PositionPlacement $placement = null,
        public ?string $title = null,
        public ?array $locales = null,
        public ?string $nodeType = null,
    ) {
    }
}
