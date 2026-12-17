<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Makes a node join or leave a realm on behalf of an actor, who must be granted NodeVoter::EDIT_REALMS on the node.
 *
 * Changes are saved in one transaction. NodeJoinedRealmEvent is dispatched after the flush; NodeLeftRealmEvent
 * before the removal is flushed, while the realm node still has its id; both inside the transaction. The realm
 * nodes the node descendants inherit are written in the transaction when the node joins a realm; they are removed
 * asynchronously, after the commit, when it leaves a realm.
 */
final readonly class NodeRealmManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A node joins a realm once: joining it again is a violation, as an unknown inheritance type or AUTO (written by
     * Roadiz on inheriting nodes only: one written by hand would be removed when inherited realm nodes are cleaned).
     *
     * @throws AccessDeniedException when the actor may not change the node realms
     */
    public function checkJoin(Actor $actor, Node $node, Realm $realm, string $inheritanceType = RealmInterface::INHERITANCE_ROOT): CheckResult
    {
        return $this->planJoin($actor, $node, $realm, $inheritanceType)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the node realms
     * @throws ValidationFailedException when the node already joined the realm or the inheritance type is unknown or AUTO
     */
    public function join(Actor $actor, Node $node, Realm $realm, string $inheritanceType = RealmInterface::INHERITANCE_ROOT): RealmNode
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $realmNode] = $this->planJoin($actor, $node, $realm, $inheritanceType);
        $result->throwIfInvalid($realmNode);

        return $this->transactionRunner->run(function () use ($actor, $realmNode): RealmNode {
            $manager = $this->manager();
            $manager->persist($realmNode);
            $manager->flush();
            $this->eventDispatcher->dispatch(new NodeJoinedRealmEvent($realmNode));
            $this->log($actor, 'node.%node%.joined.%realm%', $realmNode);

            return $realmNode;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the node realms
     */
    public function checkLeave(Actor $actor, RealmNode $realmNode): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_REALMS, $realmNode->getNode());

        return new CheckResult(changes: [
            self::path($realmNode) => ['from' => $realmNode->getInheritanceType(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the node realms
     */
    public function leave(Actor $actor, RealmNode $realmNode): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkLeave($actor, $realmNode);

        $this->transactionRunner->run(function () use ($actor, $realmNode): void {
            $this->eventDispatcher->dispatch(new NodeLeftRealmEvent($realmNode));
            $manager = $this->manager();
            $manager->remove($realmNode);
            $manager->flush();
            $this->log($actor, 'node.%node%.left.%realm%', $realmNode);
        });
    }

    /**
     * @return array{CheckResult, RealmNode} the check result and the realm node to save
     */
    private function planJoin(Actor $actor, Node $node, Realm $realm, string $inheritanceType): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_REALMS, $node);
        $realmNode = (new RealmNode())
            ->setNode($node)
            ->setRealm($realm)
            ->setInheritanceType($inheritanceType);

        return [
            new CheckResult($this->validator->startContext()
                ->validate($realmNode)
                ->atPath('inheritanceType')
                ->validate($inheritanceType, new Choice(choices: [
                    RealmInterface::INHERITANCE_ROOT,
                    RealmInterface::INHERITANCE_NONE,
                ]))
                ->getViolations(), [
                    self::path($realmNode) => ['from' => null, 'to' => $inheritanceType],
                ]),
            $realmNode,
        ];
    }

    private function log(Actor $actor, string $message, RealmNode $realmNode): void
    {
        $node = $realmNode->getNode();
        $context = ['entity' => $node->getNodeSources()->first() ?: $node];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, [
            '%node%' => $node->getNodeName(),
            '%realm%' => $realmNode->getRealm()->getName(),
        ]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(RealmNode::class)
            ?? throw new \LogicException('No entity manager for realm nodes.');
    }

    private static function path(RealmNode $realmNode): string
    {
        return sprintf('nodes/%s/realms/%s', $realmNode->getNode()->getId(), $realmNode->getRealm()->getId());
    }
}
