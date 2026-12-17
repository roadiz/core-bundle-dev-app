<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message;

final readonly class CleanRealmNodeInheritanceMessage implements AsyncMessage
{
    public function __construct(
        private int|string|null $nodeId,
        private int|string|null $realmId,
        /*
         * The realm node leaving the realm, when known: any other ROOT realm node
         * on the node means it joined the realm again before this message was handled.
         */
        private int|string|null $realmNodeId = null,
    ) {
    }

    public function getNodeId(): int|string|null
    {
        return $this->nodeId;
    }

    public function getRealmId(): int|string|null
    {
        return $this->realmId;
    }

    public function getRealmNodeId(): int|string|null
    {
        return $this->realmNodeId ?? null;
    }
}
