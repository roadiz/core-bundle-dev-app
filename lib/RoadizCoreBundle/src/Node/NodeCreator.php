<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\EntityHandler\NodeHandler;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates a node with its first node-source on behalf of an actor.
 *
 * The actor must be granted CREATE on the parent (CREATE_AT_ROOT without parent), the status role on the parent
 * to set a status or display flags other than the defaults (the node-type default for the visibility, plus the
 * deletion role for the deleted status), and the tags role plus TagVoter::ATTACH to tag the new node. A node-type not
 * allowed under the parent (ChildTypePolicy) and a placement sibling that is not a child of the parent are
 * violations. The node is created in one transaction; NodeCreatedEvent and NodesSourcesCreatedEvent are dispatched
 * after the flush, inside the transaction.
 */
final readonly class NodeCreator
{
    public function __construct(
        private NodeFactory $nodeFactory,
        private DecoratedNodeTypes $nodeTypes,
        private NodeChrootResolver $chrootResolver,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private ChildTypePolicy $childTypePolicy,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private HandlerFactoryInterface $handlerFactory,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the node as described
     */
    public function check(Actor $actor, NodeCreationInput $input): CheckResult
    {
        $this->denyUnlessCanCreateUnder($actor, $input->parent);

        $node = $input->node;
        if (
            (null !== $input->visible && $input->visible !== $this->isVisibleByDefault($input))
            || (null !== $node && (NodeStatus::DRAFT !== $node->getStatus() || $node->isLocked() || $node->isShadow() || $node->isHidingChildren()))
        ) {
            // The new node does not exist yet: vote on its parent. The actor chroot itself is excluded from
            // EDIT_STATUS while its children are not, so at root or under the chroot the status role is enough.
            $chroot = $actor->isSystem() ? null : $this->chrootResolver->getChroot($actor->token->getUser());
            if (null === $input->parent || (null !== $chroot && $input->parent->getId() === $chroot->getId())) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_NODES_STATUS');
            } else {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_STATUS, $input->parent);
            }
            // A node created in the trash is a deleted node: the deletion role is required too.
            if (NodeStatus::DELETED === $node?->getStatus()) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_NODES_DELETE');
            }
        }

        if (null !== $input->tag) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_TAGS');
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::ATTACH, $input->tag);
        }

        $violations = new ConstraintViolationList();
        if (null !== $violation = $this->childTypePolicy->violation($input->parent, $input->nodeType->getName(), $input, 'nodeType')) {
            $violations->add($violation);
        }
        if (null !== $input->title && '' === StringHandler::slugify($input->title)) {
            // The node name derives from the title: a title without any letter or digit cannot name a node.
            $violations->add(new ConstraintViolation($this->translator->trans('This value should not be blank.', [], 'validators'), 'This value should not be blank.', [], $input, 'title', $input->title));
        }
        $sibling = $input->placement?->reference;
        if (null !== $sibling && (!$sibling instanceof Node || $sibling->getParent() !== $input->parent)) {
            $parameters = ['{{ field }}' => 'sibling'];
            $violations->add(new ConstraintViolation(
                $this->translator->trans('The "{{ field }}" node must be another child of the new parent.', $parameters, 'validators'),
                'The "{{ field }}" node must be another child of the new parent.',
                $parameters,
                $input,
                'placement.sibling',
                $sibling->getId(),
            ));
        }

        return new CheckResult($violations);
    }

    /**
     * @param (\Closure(): NodesSources)|null      $build  builds the new node-source (persisted, not flushed) instead of
     *                                                     the default build from $input, for controllers with their own
     *                                                     building ($input title, tag, pushToTop and placement
     *                                                     are then ignored);
     *                                                     a node built under another parent is voted again, and
     *                                                     its node-type is checked against its real parent
     * @param (\Closure(NodesSources): mixed)|null $events dispatches the events after the flush, instead of
     *                                                     NodeCreatedEvent and NodesSourcesCreatedEvent
     *
     * @return NodesSources the first node-source of the new node
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the node as described
     * @throws ValidationFailedException when the node-type is not allowed under the parent or the sibling is not its child
     */
    public function create(Actor $actor, NodeCreationInput $input, ?\Closure $build = null, ?\Closure $events = null): NodesSources
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $input)->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $input, $build, $events): NodesSources {
            if (null !== $build) {
                $source = $build();
                $parent = $source->getNode()->getParent();
                if ($parent !== $input->parent) {
                    $this->denyUnlessCanCreateUnder($actor, $parent);
                }
                if (null !== $violation = $this->childTypePolicy->violation($parent, $source->getNode()->getNodeTypeName(), $input, 'nodeType')) {
                    throw new ValidationFailedException($input, new ConstraintViolationList([$violation]));
                }
            } else {
                $source = $this->build($input);
            }
            $node = $source->getNode();
            $this->managerRegistry->getManagerForClass(Node::class)?->flush();
            if (null === $build && \in_array($input->placement?->position, [PositionPlacement::BEFORE, PositionPlacement::AFTER], true)) {
                // The new node sits between two integer positions: renumber its siblings, itself included.
                $handler = $this->handlerFactory->getHandler($node);
                if ($handler instanceof NodeHandler) {
                    $handler->setNode($node)->cleanPositions();
                }
                $this->managerRegistry->getManagerForClass(Node::class)?->flush();
            }

            if (null !== $events) {
                $events($source);
            } else {
                $this->eventDispatcher->dispatch(new NodeCreatedEvent($node));
                $this->eventDispatcher->dispatch(new NodesSourcesCreatedEvent($source));
            }

            $context = ['entity' => $source];
            if ($actor->isSystem()) {
                $context['username'] = 'system';
            }
            $this->logger->info($this->translator->trans('node.%name%.created', ['%name%' => $node->getNodeName()]), $context);

            return $source;
        });
    }

    private function build(NodeCreationInput $input): NodesSources
    {
        $node = $input->node ?? new Node();
        $node->setNodeTypeName($input->nodeType->getName());
        $node->setVisible($input->visible ?? $this->isVisibleByDefault($input));
        $title = $input->title ?? sprintf(
            '%s %s',
            $this->nodeTypes->get($input->nodeType->getName())?->getDisplayName() ?? $input->nodeType->getName(),
            uniqid(),
        );
        if (null !== $input->tag) {
            $node->addTag($input->tag);
        }
        $placement = $input->placement ?? ($input->pushToTop ? PositionPlacement::first() : null);
        if (PositionPlacement::FIRST === $placement?->position) {
            // Before the persist: LeafEntityLifeCycleSubscriber then renumbers the siblings below the new node.
            $node->setPosition(0.5);
        } elseif (null !== $placement && PositionPlacement::LAST !== $placement->position) {
            $node->setPosition($placement->resolvePosition());
        }
        $this->nodeFactory->create($title, $input->nodeType, $input->translation, $node, $input->parent);

        return $node->getNodeSources()->first() ?: throw new \LogicException('The new node has no node-source.');
    }

    private function isVisibleByDefault(NodeCreationInput $input): bool
    {
        return $this->nodeTypes->get($input->nodeType->getName())?->isNodesVisibleByDefault() ?? true;
    }

    private function denyUnlessCanCreateUnder(Actor $actor, ?Node $parent): void
    {
        if (null === $parent) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE_AT_ROOT);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE, $parent);
        }
    }
}
