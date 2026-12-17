<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message;

final class CleanRealmNodeInheritanceMessage implements AsyncMessage
{
    /**
     * @param int|string|null $realmNodeId The realm node leaving the realm, when known: any other
     *                                     ROOT realm node on the node means it joined the realm again
     *                                     before this message was handled.
     */
    public function __construct(
        private readonly int|string|null $nodeId,
        private readonly int|string|null $realmId,
        private readonly int|string|null $realmNodeId = null,
    ) {
    }

    /**
     * @return int|string|null
     */
    public function getNodeId(): int|string|null
    {
        return $this->nodeId;
    }

    /**
     * @return int|string|null
     */
    public function getRealmId(): int|string|null
    {
        return $this->realmId;
    }

    public function getRealmNodeId(): int|string|null
    {
        return $this->realmNodeId ?? null;
    }
}
