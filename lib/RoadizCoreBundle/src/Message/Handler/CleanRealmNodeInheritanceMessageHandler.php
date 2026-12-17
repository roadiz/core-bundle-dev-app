<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class CleanRealmNodeInheritanceMessageHandler
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private RealmNodeRepository $realmNodeRepository,
        private RealmRepository $realmRepository,
        private NodeOffspringResolverInterface $nodeOffspringResolver,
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
         * Messages are handled asynchronously, in any order: check the realm
         * nodes as they are now. If the node or one of its ancestors holds the
         * realm as ROOT, its whole offspring still inherits it. The realm node
         * leaving the realm is ignored, as it may not be flushed yet. When the
         * message does not tell which one it is, every node own realm node is.
         */
        $lineageIds = [];
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $lineageIds[] = $ancestor->getId();
        }
        foreach ($this->realmNodeRepository->findByNodeIdsAndRealmId($lineageIds, $message->getRealmId()) as $realmNode) {
            if (RealmInterface::INHERITANCE_ROOT !== $realmNode->getInheritanceType()) {
                continue;
            }
            if (
                $realmNode->getNode()->getId() === $node->getId()
                && (null === $message->getRealmNodeId() || (string) $realmNode->getId() === (string) $message->getRealmNodeId())
            ) {
                continue;
            }

            return;
        }

        $childrenIds = $this->nodeOffspringResolver->getAllOffspringIds($node);
        $realmNodes = $this->realmNodeRepository->findByNodeIdsAndRealmId(
            $childrenIds,
            $message->getRealmId()
        );

        /*
         * Offspring holding the realm as ROOT keep it, and so does their own offspring.
         * The node itself (included in its offspring ids) is not one of them.
         */
        $keptNodeIds = [];
        foreach ($realmNodes as $realmNode) {
            $rootNode = $realmNode->getNode();
            if (
                $rootNode->getId() !== $node->getId()
                && RealmInterface::INHERITANCE_ROOT === $realmNode->getInheritanceType()
            ) {
                $keptNodeIds[$rootNode->getId()] = true;
                foreach ($this->nodeOffspringResolver->getAllOffspringIds($rootNode) as $offspringId) {
                    $keptNodeIds[$offspringId] = true;
                }
            }
        }

        foreach ($realmNodes as $realmNode) {
            if (!isset($keptNodeIds[$realmNode->getNode()->getId()])) {
                $this->managerRegistry->getManager()->remove($realmNode);
            }
        }

        $this->managerRegistry->getManager()->flush();
    }
}
