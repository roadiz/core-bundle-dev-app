<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Workflow\PreAuthorizedNodeTransitions;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Guards node transitions with the current security token, except for a transition
 * NodeTransitionApplier already voted for an explicit actor. A locked node is always refused.
 */
final readonly class NodeStatusGuardListener implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private PreAuthorizedNodeTransitions $preAuthorizedTransitions,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'workflow.node.guard' => ['guard'],
            'workflow.node.guard.publish' => ['guardPublish'],
            'workflow.node.guard.review' => ['guardReview'],
            'workflow.node.guard.reject' => ['guardReject'],
            'workflow.node.guard.unarchive' => ['guardUnarchive'],
            'workflow.node.guard.archive' => ['guardArchive'],
            'workflow.node.guard.delete' => ['guardDelete'],
            'workflow.node.guard.undelete' => ['guardUndelete'],
            'workflow.node.completed.publish' => ['onPublish'],
        ];
    }

    /*
     * Ensure that every node nodes-sources publishedAt is set to now() when a node is published.
     */
    public function onPublish(CompletedEvent $event): void
    {
        $node = $event->getSubject();
        if (!$node instanceof Node) {
            return;
        }

        foreach ($node->getNodeSources() as $nodesSources) {
            if (null === $nodesSources->getPublishedAt()) {
                $nodesSources->setPublishedAt(new \DateTime());
            }
        }
    }

    public function guard(GuardEvent $event): void
    {
        /** @var Node $node */
        $node = $event->getSubject();
        if ($node->isLocked()) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'A locked node cannot change its status.',
                '1'
            ));
        }
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_CONTENT, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to edit this node.',
                '1'
            ));
        }
    }

    public function guardPublish(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_STATUS, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to publish this node.',
                '1'
            ));
        }
    }

    /*
     * Review can unpublish a node.
     */
    public function guardReview(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_STATUS, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to review this node.',
                '1'
            ));
        }
    }

    /*
     * Reject can unpublish a node.
     */
    public function guardReject(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_STATUS, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to reject this node.',
                '1'
            ));
        }
    }

    public function guardUnarchive(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_STATUS, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to unarchive this node.',
                '1'
            ));
        }
    }

    public function guardArchive(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::EDIT_STATUS, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to archive this node.',
                '1'
            ));
        }
    }

    public function guardDelete(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::DELETE, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to delete this node.',
                '1'
            ));
        }
    }

    public function guardUndelete(GuardEvent $event): void
    {
        if (!$this->isPreAuthorized($event) && !$this->security->isGranted(NodeVoter::DELETE, $event->getSubject())) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'User is not allowed to restore this node.',
                '1'
            ));
        }
    }

    private function isPreAuthorized(GuardEvent $event): bool
    {
        $node = $event->getSubject();

        return $node instanceof Node && $this->preAuthorizedTransitions->isPreAuthorized($node, $event->getTransition()->getName());
    }
}
