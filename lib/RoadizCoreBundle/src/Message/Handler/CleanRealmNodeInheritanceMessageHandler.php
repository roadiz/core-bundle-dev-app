<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class CleanRealmNodeInheritanceMessageHandler
{
    public function __construct(
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private RealmRepository $realmRepository,
        private RealmNodeInheritance $realmNodeInheritance,
    ) {
    }

    public function __invoke(CleanRealmNodeInheritanceMessage $message): void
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

        /*
         * Messages are handled asynchronously, in any order: the realm nodes are checked as they are now. The realm
         * node that left is already removed, as this message is sent after the commit: a realm node on the node
         * itself means it joined the realm again.
         */
        $this->realmNodeInheritance->clean($node, $message->getRealmId());
    }
}
