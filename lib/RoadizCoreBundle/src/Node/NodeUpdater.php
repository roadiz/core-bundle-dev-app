<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Event\Node\NodePathChangedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeVisibilityChangedEvent;
use RZ\Roadiz\CoreBundle\Node\Exception\SameNodeUrlException;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Updates node settings (name, flags, children order, TTL, home, stack types) on behalf of an actor.
 *
 * Each changed field is voted: EDIT_STATUS for the display and lock flags, EDIT_HOME for home, EDIT_SETTING for
 * the others. Changes are saved in one transaction; NodePathChangedEvent (when the node URLs changed),
 * NodeVisibilityChangedEvent (when visibility changed) and NodeUpdatedEvent are dispatched after the flush,
 * inside the transaction. checkMany() and applyMany() change the visibility of several nodes (bulk actions), with
 * the same events for each changed node.
 */
final readonly class NodeUpdater
{
    public function __construct(
        private NodeMover $nodeMover,
        private NodeTypes $nodeTypes,
        private NodeNamePolicyInterface $nodeNamePolicy,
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
     * @throws AccessDeniedException when the actor may not change one of the changed fields
     */
    public function check(Actor $actor, Node $node, NodeSettingsInput $input): CheckResult
    {
        $changes = $this->changes($node, $input);
        foreach (array_keys($changes) as $field) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, match (true) {
                'home' === $field => NodeVoter::EDIT_HOME,
                \in_array($field, NodeSettingsInput::STATUS_FIELDS, true) => NodeVoter::EDIT_STATUS,
                default => NodeVoter::EDIT_SETTING,
            }, $node);
        }

        $violations = $this->validator->validate($input);
        $nameViolations = array_filter(iterator_to_array($violations), fn ($violation) => 'nodeName' === $violation->getPropertyPath());
        if (isset($changes['nodeName']) && [] === $nameViolations) {
            // The slug is what gets saved: validate it, not the raw input.
            $slug = (string) $changes['nodeName']['to'];
            foreach ($this->validator->validate($slug, [new NotBlank(), new Length(max: 255)]) as $violation) {
                $violations->add(new ConstraintViolation($violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $input, 'nodeName', $slug, null, $violation->getCode()));
            }
            // A legacy name only changing case is still the node's own.
            if ('' !== $slug && $slug !== mb_strtolower($node->getNodeName()) && $this->nodeNamePolicy->isNodeNameAlreadyUsed($slug)) {
                $violations->add(new ConstraintViolation($this->translator->trans('nodeName.alreadyExists'), 'nodeName.alreadyExists', [], $input, 'nodeName', $slug));
            }
        }

        $result = [];
        foreach ($changes as $field => $change) {
            $result[sprintf('nodes/%s/%s', $node->getId(), $field)] = $change;
        }

        return new CheckResult($violations, $result);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change one of the changed fields
     * @throws ValidationFailedException when the settings are invalid or the node name is already used
     */
    public function update(Actor $actor, Node $node, NodeSettingsInput $input): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $node, $input)->throwIfInvalid($input);
        $changes = $this->changes($node, $input);
        if ([] === $changes) {
            return $node;
        }

        return $this->transactionRunner->run(function () use ($actor, $node, $input, $changes): Node {
            $oldPaths = $this->paths($node);

            if (isset($changes['nodeName'])) {
                $node->setNodeName($input->nodeName);
            }
            $node->setDynamicNodeName($input->dynamicNodeName);
            $node->setHome($input->home);
            $node->setVisible($input->visible);
            $node->setHidingChildren($input->hideChildren);
            $node->setLocked($input->locked);
            if (isset($changes['locked']) && $input->locked) {
                // A locked node keeps its name.
                $node->setDynamicNodeName(false);
            }
            // Last: a shadow node is locked and keeps its name.
            $node->setShadow($input->shadow);
            $node->setChildrenOrder($input->childrenOrder);
            $node->setChildrenOrderDirection($input->childrenOrderDirection);
            $node->setTtl($input->ttl);

            $this->flushAndDispatch($actor, $node, $oldPaths, isset($changes['visible']));

            return $node;
        });
    }

    /**
     * Checks changing the visibility of several nodes; each node is voted EDIT_STATUS, as the back-office toggle.
     *
     * @param list<Node> $nodes
     *
     * @throws AccessDeniedException when the actor may not change the status flags of one of the nodes
     */
    public function checkMany(Actor $actor, array $nodes, bool $visible): CheckResult
    {
        return new CheckResult(changes: $this->planVisibility($actor, $nodes, $visible)[0]);
    }

    /**
     * Changes the visibility of several nodes, in one transaction; nodes already in this visibility are left unchanged.
     *
     * @param list<Node> $nodes
     *
     * @return int how many nodes changed
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the status flags of one of the nodes
     */
    public function applyMany(Actor $actor, array $nodes, bool $visible): int
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [, $changed] = $this->planVisibility($actor, $nodes, $visible);
        if ([] === $changed) {
            return 0;
        }

        $this->transactionRunner->run(function () use ($actor, $changed, $visible): void {
            // Invisible nodes are left out of their descendants' URLs: paths are read before any change, as update().
            $oldPaths = array_map($this->paths(...), $changed);
            foreach ($changed as $node) {
                $node->setVisible($visible);
            }
            $this->managerRegistry->getManagerForClass(Node::class)?->flush();
            foreach ($changed as $i => $node) {
                $this->dispatch($actor, $node, $oldPaths[$i], true);
            }
        });

        return \count($changed);
    }

    /**
     * Votes every node, then lists those whose visibility changes.
     *
     * @param list<Node> $nodes
     *
     * @return array{array<string, array{from: bool, to: bool}>, list<Node>}
     */
    private function planVisibility(Actor $actor, array $nodes, bool $visible): array
    {
        $changes = [];
        $changed = [];
        foreach ($nodes as $node) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_STATUS, $node);
            if ($node->isVisible() !== $visible) {
                $changes[sprintf('nodes/%s/visible', $node->getId())] = ['from' => $node->isVisible(), 'to' => $visible];
                $changed[] = $node;
            }
        }

        return [$changes, $changed];
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the node settings
     */
    public function addStackType(Actor $actor, Node $node, NodeType $nodeType): Node
    {
        return $this->changeStackTypes($actor, $node, fn () => $node->addStackType($nodeType));
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the node settings
     */
    public function removeStackType(Actor $actor, Node $node, NodeType $nodeType): Node
    {
        return $this->changeStackTypes($actor, $node, fn () => $node->removeStackType($nodeType));
    }

    /**
     * Replacing the stack types of a node is voted EDIT_SETTING only when they change, as check() votes changed fields
     * only. An added name that is not the name of a node-type (unknown, or a node-source class) is a violation.
     *
     * @param list<string> $nodeTypeNames node-type names, each kept once
     *
     * @throws AccessDeniedException when the actor may not change the node settings
     */
    public function checkStackTypes(Actor $actor, Node $node, array $nodeTypeNames): CheckResult
    {
        $from = self::stackTypeNames($node);
        $to = array_values(array_unique($nodeTypeNames));
        sort($to);
        if ($from === $to) {
            return new CheckResult();
        }
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_SETTING, $node);
        $violations = new ConstraintViolationList();
        foreach ($nodeTypeNames as $index => $name) {
            // The bag also indexes node-types by node-source class: only the canonical name is a stack type.
            if (!\in_array($name, $from, true) && $this->nodeTypes->get($name)?->getName() !== $name) {
                $violations->add(new ConstraintViolation($this->translator->trans('This node type does not exist.', [], 'validators'), 'This node type does not exist.', [], $node, sprintf('stackTypes[%d]', $index), $name));
            }
        }

        return new CheckResult($violations, [
            sprintf('nodes/%s/stackTypes', $node->getId()) => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * Replaces the stack types of a node in one transaction: those left out are removed, the others added.
     *
     * @param list<string> $nodeTypeNames node-type names, each kept once
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the node settings
     * @throws ValidationFailedException when an added node-type does not exist
     */
    public function setStackTypes(Actor $actor, Node $node, array $nodeTypeNames): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkStackTypes($actor, $node, $nodeTypeNames);
        $result->throwIfInvalid($nodeTypeNames);
        if ([] === $result->changes) {
            return $node;
        }

        return $this->transactionRunner->run(function () use ($actor, $node, $nodeTypeNames): Node {
            $current = self::stackTypeNames($node);
            foreach ($node->getStackTypes()->toArray() as $stackType) {
                if (!\in_array($stackType->getNodeTypeName(), $nodeTypeNames, true)) {
                    $node->getStackTypes()->removeElement($stackType);
                }
            }
            foreach (array_diff($nodeTypeNames, $current) as $name) {
                $node->addStackType($this->nodeTypes->get($name) ?? throw new \LogicException('Checked node-type.'));
            }
            $this->flushAndDispatch($actor, $node, [], false);

            return $node;
        });
    }

    /**
     * @return list<string> stack type names of a node, sorted
     */
    public static function stackTypeNames(Node $node): array
    {
        $names = array_values(array_map(fn (StackType $stackType) => $stackType->getNodeTypeName(), $node->getStackTypes()->toArray()));
        sort($names);

        return $names;
    }

    private function changeStackTypes(Actor $actor, Node $node, \Closure $change): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_SETTING, $node);

        return $this->transactionRunner->run(function () use ($actor, $node, $change): Node {
            $change();
            $this->flushAndDispatch($actor, $node, [], false);

            return $node;
        });
    }

    /**
     * @param array<string, string> $oldPaths
     */
    private function flushAndDispatch(Actor $actor, Node $node, array $oldPaths, bool $visibilityChanged): void
    {
        $this->managerRegistry->getManagerForClass(Node::class)?->flush();
        $this->dispatch($actor, $node, $oldPaths, $visibilityChanged);
    }

    /**
     * @param array<string, string> $oldPaths
     */
    private function dispatch(Actor $actor, Node $node, array $oldPaths, bool $visibilityChanged): void
    {
        if (\count($oldPaths) > 0 && !$node->isHome()) {
            $this->eventDispatcher->dispatch(new NodePathChangedEvent($node, $oldPaths));
        }
        if ($visibilityChanged) {
            $this->eventDispatcher->dispatch(new NodeVisibilityChangedEvent($node));
        }
        $this->eventDispatcher->dispatch(new NodeUpdatedEvent($node));

        $context = ['entity' => $node->getNodeSources()->first() ?: $node];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans('node.%name%.updated', ['%name%' => $node->getNodeName()]), $context);
    }

    /**
     * @return array<string, string> the node URLs by locale, when they could change
     */
    private function paths(Node $node): array
    {
        if ($node->isHome() || !$this->nodeTypes->get($node->getNodeTypeName())?->isReachable()) {
            return [];
        }
        try {
            return $this->nodeMover->getNodeSourcesUrls($node);
        } catch (SameNodeUrlException) {
            return [];
        }
    }

    /**
     * @return array<string, array{from: scalar|null, to: scalar|null}>
     */
    private function changes(Node $node, NodeSettingsInput $input): array
    {
        $current = NodeSettingsInput::fromNode($node);
        $changes = [];
        foreach (get_object_vars($input) as $field => $value) {
            $from = $current->{$field};
            if ($from === $value) {
                continue;
            }
            // A stored name may predate slugs (capitals): unchanged input or same slug keeps it.
            $to = 'nodeName' === $field ? StringHandler::slugify($value) : $value;
            if ($from !== $to) {
                $changes[$field] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }
}
