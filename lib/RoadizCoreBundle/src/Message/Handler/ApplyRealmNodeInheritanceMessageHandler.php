<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use RZ\Roadiz\CoreBundle\Message\ApplyRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Reconciles the realm inheritance of a node subtree: realm nodes are already written when a node joins a realm,
 * this writes any one still missing.
 */
#[AsMessageHandler]
final readonly class ApplyRealmNodeInheritanceMessageHandler
{
    public function __construct(
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private RealmRepository $realmRepository,
        private RealmNodeInheritance $realmNodeInheritance,
    ) {
    }

    public function __invoke(ApplyRealmNodeInheritanceMessage $message): void
    {
        if (null === $message->getRealmId()) {
            return;
        }
        $node = $this->allStatusesNodeRepository->find($message->getNodeId());
        $realm = $this->realmRepository->find($message->getRealmId());

        if (null === $node) {
            throw new UnrecoverableMessageHandlingException('Node does not exist');
        }
        if (null === $realm) {
            throw new UnrecoverableMessageHandlingException('Realm does not exist');
        }

        $this->realmNodeInheritance->apply($node, $realm->getId());
    }
}
