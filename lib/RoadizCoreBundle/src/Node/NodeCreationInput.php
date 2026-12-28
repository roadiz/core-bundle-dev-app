<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;

/**
 * What to create: a node of $nodeType under $parent (null for the root) with one node-source in $translation,
 * titled $title (a unique title is generated when null), optionally tagged and pushed before its siblings.
 *
 * $node is a new, unpersisted node prepared by the caller (a back-office form): its status and display flags
 * are kept, and voted when they differ from the defaults, except its visibility.
 *
 * $visible is the new node visibility: null for its node-type default (NodeType::isNodesVisibleByDefault()),
 * voted when it differs from that default.
 *
 * $placement puts the new node first, last, or before or after a sibling (a child of $parent); null appends it,
 * or puts it first with $pushToTop.
 */
final readonly class NodeCreationInput
{
    public function __construct(
        public NodeTypeInterface $nodeType,
        public TranslationInterface $translation,
        public ?Node $parent = null,
        public ?string $title = null,
        public ?Tag $tag = null,
        public bool $pushToTop = false,
        public ?Node $node = null,
        public ?bool $visible = null,
        public ?PositionPlacement $placement = null,
    ) {
    }
}
