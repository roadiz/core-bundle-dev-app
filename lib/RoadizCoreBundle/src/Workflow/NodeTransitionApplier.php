<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Workflow;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\TransitionBlockerList;

/**
 * Applies a node workflow transition on behalf of an explicit actor, whatever the current security token.
 *
 * The actor is voted on the transition attribute(s) of each node first (the system actor is not voted on),
 * then the transition is applied while marked as pre-authorized: NodeStatusGuardListener does not vote
 * again on the current token, but still refuses locked nodes. A read-only actor is refused.
 * This service does not flush.
 */
final readonly class NodeTransitionApplier
{
    /**
     * Each transition needs what the back-office checks today: the atomic attributes the workflow
     * guards vote (EDIT_CONTENT and the status, or delete, permission), so that a project voter or
     * NodeVoter override deciding them is never bypassed, plus the transition attribute if any.
     */
    private const array TRANSITION_ATTRIBUTES = [
        'publish' => [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_STATUS, NodeVoter::PUBLISH],
        'reject' => [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_STATUS, NodeVoter::UNPUBLISH],
        'archive' => [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_STATUS, NodeVoter::ARCHIVE],
        'review' => [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_STATUS],
        'unarchive' => [NodeVoter::EDIT_CONTENT, NodeVoter::EDIT_STATUS],
        'delete' => [NodeVoter::EDIT_CONTENT, NodeVoter::DELETE],
        'undelete' => [NodeVoter::EDIT_CONTENT, NodeVoter::DELETE, NodeVoter::UNDELETE],
    ];

    public function __construct(
        private Registry $registry,
        private ActorAuthorizationChecker $authorizationChecker,
        private PreAuthorizedNodeTransitions $preAuthorizedTransitions,
    ) {
    }

    /**
     * @throws ReadOnlyActorException        when the actor is read-only
     * @throws AccessDeniedException         when the actor may not apply the transition on the node
     * @throws NotEnabledTransitionException when the transition is not enabled (current status, locked node)
     */
    public function apply(Actor $actor, Node $node, string $transition): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->denyAccessUnlessGranted($actor, $node, $transition);
        $this->preAuthorizedTransitions->run(
            $node,
            $transition,
            fn () => $this->registry->get($node)->apply($node, $transition)
        );
    }

    /**
     * Votes the actor as apply() does, then lists what would block the transition (current status,
     * locked node), without applying it. A read-only actor may check.
     *
     * @throws AccessDeniedException when the actor may not apply the transition on the node
     */
    public function check(Actor $actor, Node $node, string $transition): TransitionBlockerList
    {
        $this->denyAccessUnlessGranted($actor, $node, $transition);

        return $this->preAuthorizedTransitions->run(
            $node,
            $transition,
            fn () => $this->registry->get($node)->buildTransitionBlockerList($node, $transition)
        );
    }

    /**
     * Applies the transition on the node and its descendants, skipping each node where it is not enabled
     * (current status, locked node), as NodeHandler does. The actor must be granted on every node,
     * otherwise nothing is applied.
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not apply the transition on one of the nodes
     */
    public function applyRecursively(Actor $actor, Node $node, string $transition): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $nodes = self::collect($node);
        foreach ($nodes as $item) {
            $this->denyAccessUnlessGranted($actor, $item, $transition);
        }

        foreach ($nodes as $item) {
            $this->preAuthorizedTransitions->run($item, $transition, function () use ($item, $transition): void {
                $workflow = $this->registry->get($item);
                if ($workflow->can($item, $transition)) {
                    $workflow->apply($item, $transition);
                }
            });
        }
    }

    private function denyAccessUnlessGranted(Actor $actor, Node $node, string $transition): void
    {
        $attributes = self::TRANSITION_ATTRIBUTES[$transition]
            ?? throw new \InvalidArgumentException(sprintf('Node transition "%s" has no authorization attribute.', $transition));

        foreach ($attributes as $attribute) {
            if (!$this->authorizationChecker->isGranted($actor, $attribute, $node)) {
                $exception = new AccessDeniedException(sprintf('Actor is not allowed to %s node #%s.', $transition, $node->getId()));
                $exception->setAttributes([$attribute]);
                $exception->setSubject($node);

                throw $exception;
            }
        }
    }

    /**
     * @return list<Node> the node, then its descendants, parents before children
     */
    public static function collect(Node $node): array
    {
        $nodes = [$node];
        foreach ($node->getChildren() as $child) {
            $nodes = [...$nodes, ...self::collect($child)];
        }

        return $nodes;
    }
}
