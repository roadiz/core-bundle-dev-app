<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\Node\NodePathChangedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\Exception\SameNodeUrlException;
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
 * Moves a node under a new parent and/or to a new position on behalf of an actor.
 *
 * The actor must be granted MOVE on the node, and CREATE on the new parent (CREATE_AT_ROOT without parent).
 * A locked node, a move under the node itself or one of its descendants, and a sibling reference outside the
 * new parent are refused, as a node-type not allowed under a new parent (ChildTypePolicy). NodePathChangedEvent
 * (when the node URLs existed), NodeUpdatedEvent and NodesSourcesUpdatedEvent are dispatched after the flush,
 * inside the transaction. moveAndReport() also returns the node URLs before the move that NodePathChangedEvent
 * carried, i.e. the redirected paths (only in `prod`, see NodeRedirectionSubscriber).
 */
final readonly class NodeMoverService
{
    public function __construct(
        private NodeMover $nodeMover,
        private NodeTypes $nodeTypes,
        private ActorAuthorizationChecker $authorizationChecker,
        private ChildTypePolicy $childTypePolicy,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param LeafMoveInput<Node> $input
     *
     * @throws AccessDeniedException when the actor may not move the node or create under the new parent
     */
    public function check(Actor $actor, Node $node, LeafMoveInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::MOVE, $node);
        if (null === $input->parent) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE_AT_ROOT);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE, $input->parent);
        }

        $violations = new ConstraintViolationList();
        if ($node->isLocked()) {
            $violations->add($this->violation($node, 'Locked node cannot be moved.', 'locked'));
        }
        foreach ($input->foreignLeaves(Node::class) as $field) {
            $violations->add($this->violation($node, 'The "{{ field }}" item must be a node.', $field, ['{{ field }}' => $field]));
        }
        if ($input->createsCycle($node)) {
            $violations->add($this->violation($node, 'A node cannot be moved under itself or one of its descendants.', 'parent'));
        }
        foreach ($input->invalidSiblings($node) as $field) {
            $violations->add($this->violation($node, 'The "{{ field }}" node must be another child of the new parent.', $field, ['{{ field }}' => $field]));
        }
        // Only a new parent: a node already under its parent stays movable among its siblings.
        if ($node->getParent() !== $input->parent && null !== $violation = $this->childTypePolicy->violation($input->parent, $node->getNodeTypeName(), $node, 'parent')) {
            $violations->add($violation);
        }

        $changes = [];
        $id = $node->getId();
        if ($node->getParent() !== $input->parent) {
            $changes[sprintf('nodes/%s/parent', $id)] = ['from' => $node->getParent()?->getId(), 'to' => $input->parent?->getId()];
        }
        $position = $input->resolvePosition($node->getPosition());
        if ($position !== $node->getPosition()) {
            $changes[sprintf('nodes/%s/position', $id)] = ['from' => $node->getPosition(), 'to' => $position];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * @param LeafMoveInput<Node> $input
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not move the node or create under the new parent
     * @throws ValidationFailedException when the move is refused
     */
    public function move(Actor $actor, Node $node, LeafMoveInput $input): Node
    {
        return $this->moveAndReport($actor, $node, $input)->node;
    }

    /**
     * @param LeafMoveInput<Node> $input
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not move the node or create under the new parent
     * @throws ValidationFailedException when the move is refused
     */
    public function moveAndReport(Actor $actor, Node $node, LeafMoveInput $input): NodeMoveResult
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $node, $input)->throwIfInvalid($node);

        return $this->transactionRunner->run(function () use ($actor, $node, $input): NodeMoveResult {
            $oldPaths = [];
            try {
                if ($this->nodeTypes->get($node->getNodeTypeName())?->isReachable()) {
                    $oldPaths = $this->nodeMover->getNodeSourcesUrls($node);
                }
            } catch (SameNodeUrlException) {
            }

            // Flushes, then cleans sibling positions.
            $this->nodeMover->move($node, $input->parent, $input->resolvePosition($node->getPosition()));

            if (\count($oldPaths) > 0 && !$node->isHome()) {
                $this->eventDispatcher->dispatch(new NodePathChangedEvent($node, $oldPaths));
            } else {
                $oldPaths = [];
            }
            $this->eventDispatcher->dispatch(new NodeUpdatedEvent($node));
            foreach ($node->getNodeSources() as $nodeSource) {
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($nodeSource));
            }

            $context = ['entity' => $node->getNodeSources()->first() ?: $node];
            if ($actor->isSystem()) {
                $context['username'] = 'system';
            }
            $this->logger->info($this->translator->trans('node.%name%.was_moved', ['%name%' => $node->getNodeName()]), $context);

            return new NodeMoveResult($node, $oldPaths);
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
