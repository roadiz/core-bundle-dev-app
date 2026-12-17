<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Message\ApplyRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;

/**
 * Reconciles the realm inheritance of a node subtree: realm nodes are already written when a node joins a realm,
 * this writes any one still missing.
 */
final class ApplyRealmNodeInheritanceMessageHandler implements MessageHandlerInterface
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly RealmNodeInheritance $realmNodeInheritance
    ) {
    }

    public function __invoke(ApplyRealmNodeInheritanceMessage $message): void
    {
        if ($message->getRealmId() === null) {
            return;
        }
        $node = $this->managerRegistry->getRepository(Node::class)->find($message->getNodeId());
        $realm = $this->managerRegistry->getRepository(Realm::class)->find($message->getRealmId());

        if (null === $node) {
            throw new UnrecoverableMessageHandlingException('Node does not exist');
        }
        if (null === $realm) {
            throw new UnrecoverableMessageHandlingException('Realm does not exist');
        }

        $this->realmNodeInheritance->apply($node, $realm->getId());
    }
}
