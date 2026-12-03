<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Workflow;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\Registry;

/**
 * Applies a node workflow transition on behalf of an explicit actor, whatever the current security token.
 *
 * The actor token is voted on the transition attribute(s) of each node first, then the transition is
 * applied while marked as pre-authorized: NodeStatusGuardListener does not vote again on the current
 * token, but still refuses locked nodes. This service does not flush.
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
        private AccessDecisionManagerInterface $accessDecisionManager,
        private PreAuthorizedNodeTransitions $preAuthorizedTransitions,
    ) {
    }

    /**
     * @throws AccessDeniedException         when the actor may not apply the transition on the node
     * @throws NotEnabledTransitionException when the transition is not enabled (current status, locked node)
     */
    public function apply(Node $node, string $transition, TokenInterface $actor): void
    {
        $this->denyAccessUnlessGranted($node, $transition, $actor);
        $this->preAuthorizedTransitions->run(
            $node,
            $transition,
            fn () => $this->registry->get($node)->apply($node, $transition)
        );
    }

    /**
     * Applies the transition on the node and its descendants, skipping each node where it is not enabled
     * (current status, locked node), as NodeHandler does. The actor must be granted on every node,
     * otherwise nothing is applied.
     *
     * @throws AccessDeniedException when the actor may not apply the transition on one of the nodes
     */
    public function applyRecursively(Node $node, string $transition, TokenInterface $actor): void
    {
        $nodes = $this->collect($node);
        foreach ($nodes as $item) {
            $this->denyAccessUnlessGranted($item, $transition, $actor);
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

    private function denyAccessUnlessGranted(Node $node, string $transition, TokenInterface $actor): void
    {
        $attributes = self::TRANSITION_ATTRIBUTES[$transition]
            ?? throw new \InvalidArgumentException(sprintf('Node transition "%s" has no authorization attribute.', $transition));

        foreach ($attributes as $attribute) {
            if (!$this->accessDecisionManager->decide($actor, [$attribute], $node)) {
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
    private function collect(Node $node): array
    {
        $nodes = [$node];
        foreach ($node->getChildren() as $child) {
            $nodes = [...$nodes, ...$this->collect($child)];
        }

        return $nodes;
    }
}
