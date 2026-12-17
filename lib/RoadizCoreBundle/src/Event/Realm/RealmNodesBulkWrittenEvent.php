<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Event\Realm;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Realm nodes written or removed in bulk SQL, without entities, raise no Doctrine event: this one reports the nodes
 * getting or losing a realm node, once they are written (after the flush when written during one).
 */
final class RealmNodesBulkWrittenEvent extends Event
{
    /**
     * @param list<int> $nodeIds
     */
    public function __construct(private readonly array $nodeIds)
    {
    }

    /**
     * @return list<int>
     */
    public function getNodeIds(): array
    {
        return $this->nodeIds;
    }
}
