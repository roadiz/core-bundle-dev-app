<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUndeletedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Workflow\NodeTransitionApplier;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Workflow\Registry;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changes node statuses through the node workflow (publish, reject, review, archive, unarchive, delete, undelete)
 * on behalf of an actor.
 *
 * The actor must be granted the transition on every node it would touch, descendants included, before anything
 * is written. Transitions run in one transaction; NodeDeletedEvent and NodeUndeletedEvent are dispatched for each
 * given node, after the flush and inside the transaction. Workflow events are dispatched by the workflow itself.
 */
final readonly class NodeStatusTransitioner
{
    public function __construct(
        private NodeTransitionApplier $applier,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private ManagerRegistry $managerRegistry,
        private Registry $registry,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Checks one node: the transition must be enabled on it. With $recursive, descendants where it is not
     * enabled (current status, locked node) are skipped, as they would be by apply().
     *
     * @throws AccessDeniedException when the actor may not apply the transition on one of the nodes
     */
    public function check(Actor $actor, Node $node, string $transition, bool $recursive = false): CheckResult
    {
        return $this->plan($actor, [$node], $transition, $recursive, true)[0];
    }

    /**
     * Checks several nodes: nodes where the transition is not enabled are skipped.
     *
     * @param iterable<Node> $nodes
     *
     * @throws AccessDeniedException when the actor may not apply the transition on one of the nodes
     */
    public function checkMany(Actor $actor, iterable $nodes, string $transition, bool $recursive = false): CheckResult
    {
        return $this->plan($actor, array_values([...$nodes]), $transition, $recursive, false)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not apply the transition on one of the nodes
     * @throws ValidationFailedException when the transition is not enabled on the node
     */
    public function apply(Actor $actor, Node $node, string $transition, bool $recursive = false): void
    {
        $this->run($actor, [$node], $transition, $recursive, true);
    }

    /**
     * Applies the transition on several nodes (bulk actions), skipping those where it is not enabled.
     *
     * @param iterable<Node> $nodes
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not apply the transition on one of the nodes
     */
    public function applyMany(Actor $actor, iterable $nodes, string $transition, bool $recursive = false): void
    {
        $this->run($actor, array_values([...$nodes]), $transition, $recursive, false);
    }

    /**
     * @param list<Node> $nodes
     */
    private function run(Actor $actor, array $nodes, string $transition, bool $recursive, bool $strict): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $enabled] = $this->plan($actor, $nodes, $transition, $recursive, $strict);
        $result->throwIfInvalid($nodes);
        if ([] === $enabled) {
            return;
        }

        $this->transactionRunner->run(function () use ($actor, $nodes, $enabled, $transition): void {
            foreach ($enabled as $node) {
                $this->applier->apply($actor, $node, $transition);
            }
            $this->managerRegistry->getManagerForClass(Node::class)?->flush();

            foreach ($nodes as $node) {
                if (!\in_array($node, $enabled, true)) {
                    continue;
                }
                $event = match ($transition) {
                    'delete' => new NodeDeletedEvent($node),
                    'undelete' => new NodeUndeletedEvent($node),
                    default => null,
                };
                if (null !== $event) {
                    $this->eventDispatcher->dispatch($event);
                }
                $this->log($actor, $node, $transition);
            }
        });
    }

    /**
     * Votes every node first, then lists the nodes where the transition is enabled.
     *
     * @param list<Node> $nodes
     *
     * @return array{CheckResult, list<Node>}
     */
    private function plan(Actor $actor, array $nodes, string $transition, bool $recursive, bool $strict): array
    {
        $candidates = [];
        foreach ($nodes as $node) {
            foreach ($recursive ? NodeTransitionApplier::collect($node) : [$node] as $candidate) {
                $candidates[spl_object_id($candidate)] = $candidate;
            }
        }

        $blockers = [];
        foreach ($candidates as $id => $candidate) {
            $blockers[$id] = $this->applier->check($actor, $candidate, $transition);
        }

        $violations = new ConstraintViolationList();
        if ($strict) {
            foreach ($blockers[spl_object_id($nodes[0])] as $blocker) {
                $violations->add(new ConstraintViolation($this->translator->trans($blocker->getMessage(), [], 'validators'), $blocker->getMessage(), [], $nodes[0], 'status', $transition, code: $blocker->getCode()));
            }
        }

        $enabled = [];
        $changes = [];
        $warnings = [];
        foreach ($candidates as $id => $candidate) {
            if (!$blockers[$id]->isEmpty()) {
                continue;
            }
            $enabled[] = $candidate;
            $changes[sprintf('nodes/%s/status', $candidate->getId() ?? $id)] = [
                'from' => $candidate->getStatusAsString(),
                'to' => $this->targetStatus($candidate, $transition),
            ];
            if ('publish' === $transition) {
                $warnings = [...$warnings, ...$this->expiredSourceWarnings($candidate)];
            }
        }

        return [new CheckResult($violations, $changes, $warnings), $violations->count() > 0 ? [] : $enabled];
    }

    private function targetStatus(Node $node, string $transition): ?string
    {
        foreach ($this->registry->get($node)->getDefinition()->getTransitions() as $definition) {
            if ($definition->getName() === $transition && \in_array($node->getStatusAsString(), $definition->getFroms(), true)) {
                return $definition->getTos()[0] ?? null;
            }
        }

        return null;
    }

    /**
     * A published node-source whose unpublication date is past stays hidden: publishing does not change it.
     *
     * @return list<string>
     */
    private function expiredSourceWarnings(Node $node): array
    {
        $now = new \DateTimeImmutable();
        $warnings = [];
        foreach ($node->getNodeSources() as $source) {
            $unpublishedAt = $source->getUnpublishedAt();
            if (null !== $unpublishedAt && $unpublishedAt <= $now) {
                $warnings[] = $this->translator->trans('node.%id%.stays.hidden.in.%locale%.as.unpublished_at.%date%.is.past', [
                    '%id%' => $node->getId(),
                    '%locale%' => $source->getTranslation()->getLocale(),
                    '%date%' => $unpublishedAt->format('Y-m-d H:i'),
                ]);
            }
        }

        return $warnings;
    }

    private function log(Actor $actor, Node $node, string $transition): void
    {
        $message = match ($transition) {
            'delete' => $this->translator->trans('node.%name%.deleted', ['%name%' => $node->getNodeName()]),
            'undelete' => $this->translator->trans('node.%name%.undeleted', ['%name%' => $node->getNodeName()]),
            default => $this->translator->trans('node.%name%.status_changed_to.%status%', [
                '%name%' => $node->getNodeName(),
                '%status%' => $node->getStatus()->trans($this->translator),
            ]),
        };
        $context = ['entity' => $node->getNodeSources()->first() ?: $node];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($message, $context);
    }
}
