<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDuplicatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Duplicates a node with its children on behalf of an actor, next to the original node or at a given placement.
 *
 * The actor must be granted DUPLICATE on the source node and CREATE on the copy parent (CREATE_AT_ROOT without
 * parent), and the node-type of the source must be allowed under the copy parent (ChildTypePolicy). The root copy
 * is a draft (descendants keep their status) and copies keep the realms of their source, so that a copy is never less protected. NodeCreatedEvent then NodeDuplicatedEvent are dispatched after the flush, inside the transaction.
 */
final readonly class NodeDuplicatorService
{
    public function __construct(
        private NodeDuplicator $duplicator,
        private NodeMover $nodeMover,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private ChildTypePolicy $childTypePolicy,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param LeafMoveInput<Node>|null $placement where to put the copy, null for next to the source node
     *
     * @throws AccessDeniedException when the actor may not duplicate the node or create under the copy parent
     */
    public function check(Actor $actor, Node $source, ?LeafMoveInput $placement = null): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::DUPLICATE, $source);
        $parent = null === $placement ? $source->getParent() : $placement->parent;
        if (null === $parent) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE_AT_ROOT);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE, $parent);
        }

        $violations = new ConstraintViolationList();
        if ($source->isLocked()) {
            $violations->add($this->violation($source, 'Locked node cannot be duplicated.', 'locked'));
        }
        foreach ($placement?->foreignLeaves(Node::class) ?? [] as $field) {
            $violations->add($this->violation($source, 'The "{{ field }}" item must be a node.', $field, ['{{ field }}' => $field]));
        }
        foreach ($placement?->invalidSiblings() ?? [] as $field) {
            $violations->add($this->violation($source, 'The "{{ field }}" node must be a child of the new parent.', $field, ['{{ field }}' => $field]));
        }
        if (null !== $violation = $this->childTypePolicy->violation($parent, $source->getNodeTypeName(), $source, 'parent')) {
            $violations->add($violation);
        }

        return new CheckResult($violations);
    }

    /**
     * @param LeafMoveInput<Node>|null $placement      where to put the copy, null for next to the source node
     * @param bool                     $cleanPositions false to keep the positions of the copy siblings untouched (large
     *                                                 containers): the copy keeps the position of its source
     *
     * @return Node the copy
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not duplicate the node or create under the copy parent
     * @throws ValidationFailedException when the source node is locked, the placement is invalid or the node-type is
     *                                   not allowed under the copy parent
     */
    public function duplicate(Actor $actor, Node $source, ?LeafMoveInput $placement = null, bool $cleanPositions = true): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $source, $placement)->throwIfInvalid($source);
        $sourceName = $source->getNodeName();

        return $this->transactionRunner->run(function () use ($actor, $source, $placement, $sourceName, $cleanPositions): Node {
            // Flushes the copy.
            $copy = $this->duplicator->duplicate($source);
            if (null !== $placement) {
                $this->nodeMover->move($copy, $placement->parent, $placement->resolvePosition($copy->getPosition()), cleanPosition: $cleanPositions);
                $this->managerRegistry->getManagerForClass(Node::class)?->flush();
            }

            $this->eventDispatcher->dispatch(new NodeCreatedEvent($copy));
            $this->eventDispatcher->dispatch(new NodeDuplicatedEvent($copy, $cleanPositions));

            $context = ['entity' => $copy->getNodeSources()->first() ?: $copy];
            if ($actor->isSystem()) {
                $context['username'] = 'system';
            }
            $this->logger->info($this->translator->trans('duplicated.node.%name%', ['%name%' => $sourceName]), $context);

            return $copy;
        });
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(Node $node, string $message, string $path, array $parameters = []): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters, 'validators'), $message, $parameters, $node, $path, null);
    }
}
