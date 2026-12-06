<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Event\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\FilterNodeEvent;

final class NodeDuplicatedEvent extends FilterNodeEvent
{
    /**
     * @param bool $cleanPositions false to keep the positions of the copy siblings untouched
     */
    public function __construct(Node $node, public readonly bool $cleanPositions = true)
    {
        parent::__construct($node);
    }
}
