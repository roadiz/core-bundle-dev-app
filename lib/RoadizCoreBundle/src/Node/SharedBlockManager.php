<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceFieldRules;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesToNodesRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Workflow\NodeTransitionApplier;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Places, shares, unpacks and deletes shared blocks (see SharedBlockResolver) on behalf of an actor.
 *
 * Each operation chains the node services, which vote the actor, in one transaction: any failure rolls everything
 * back. The nodes created are never voted themselves: rights are checked on their parent and on the nodes they replace.
 * Pages showing the blocks are purged by the events and transitions of these services, after the commit.
 *
 * A placement or a copy replacing a node keeps its place, status and visibility, so that pages do not change; the status
 * role is needed when they are not the default ones, as for any new node. A placement inside a shared block is refused:
 * the ones the actor may not read are ignored, so that they are not revealed.
 */
final readonly class SharedBlockManager
{
    public const string NO_PLACEMENT_TYPE_ERROR = 'no_placement_type';
    public const string AMBIGUOUS_PLACEMENT_TYPE_ERROR = 'ambiguous_placement_type';
    public const string CYCLE_ERROR = 'shared_block_cycle';
    public const string NESTED_ERROR = 'nested_shared_block';
    public const string NO_COMMON_TRANSLATION_ERROR = 'no_common_translation';
    public const string NO_CONTAINER_ERROR = 'no_container';
    public const string AMBIGUOUS_CONTAINER_ERROR = 'ambiguous_container';
    public const string INVALID_CONTAINER_ERROR = 'invalid_container';
    public const string REALM_ERROR = 'realm_not_inherited';
    public const string NOT_A_PLACEMENT_ERROR = 'not_a_placement';
    public const string DELETED_ERROR = 'deleted_node';

    public function __construct(
        private SharedBlockResolver $resolver,
        private DecoratedNodeTypes $nodeTypes,
        private NodeCreator $nodeCreator,
        private NodeMoverService $nodeMover,
        private NodeDuplicatorService $nodeDuplicator,
        private NodeStatusTransitioner $transitioner,
        private NodesSourcesUpdater $nodesSourcesUpdater,
        private NodeTranslator $nodeTranslator,
        private NodeFieldRelationWriter $relationWriter,
        private NodeSourceFieldRules $fieldRules,
        private ChildTypePolicy $childTypePolicy,
        private AllStatusesNodeRepository $nodeRepository,
        private NodesToNodesRepository $nodesToNodesRepository,
        private RealmNodeRepository $realmNodeRepository,
        private RealmNodeInheritance $realmNodeInheritance,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private ManagerRegistry $managerRegistry,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The actor must be granted CREATE on the parent, and READ on a shared block that is not published.
     *
     * @throws AccessDeniedException when the actor may not create under the parent
     */
    public function checkPlace(Actor $actor, Node $parent, SharedBlockPlacementInput $input): CheckResult
    {
        return $this->planPlace($actor, $parent, $input)[0];
    }

    /**
     * Places a shared block under a parent, as a draft, in the translations they have in common.
     *
     * @return Node the placement
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create under the parent
     * @throws ValidationFailedException when the shared block cannot be placed there
     */
    public function place(Actor $actor, Node $parent, SharedBlockPlacementInput $input): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $field, $sources] = $this->planPlace($actor, $parent, $input);
        $result->throwIfInvalid($input);
        if (null === $input->block || null === $field || [] === $sources) {
            throw new \LogicException('A valid placement has a shared block, a field and node-sources.');
        }

        $block = $input->block;

        return $this->transactionRunner->run(function () use ($actor, $parent, $input, $field, $block, $sources): Node {
            $placement = $this->createPlacement($actor, $this->placementInput($field, $sources, $parent, $input->title, $input->placement), $field, $block, $sources, $input->title);
            // It shows the titles of the block: as protected as the block.
            $this->carryRealms($block, $placement);

            return $placement;
        });
    }

    /**
     * The actor must be granted MOVE on the block, CREATE on its parent and on the container, EDIT_STATUS on the block
     * when it is not a draft, and EDIT_BASE_CONTENT to rename it.
     *
     * @param string|null $title     new title of the block in its main translation; the placement keeps the former one
     * @param Node|null   $container where to move the block, required when the actor may create under several ones
     * @param string|null $nodeType  node-type of the placement, required when several ones accept the block
     *
     * @throws AccessDeniedException when the actor may not share the block
     */
    public function checkShare(Actor $actor, Node $block, ?string $title = null, ?Node $container = null, ?string $nodeType = null): CheckResult
    {
        return $this->planShare($actor, $block, $title, $container, $nodeType)[0];
    }

    /**
     * Moves a block, with its descendants, into a container of shared blocks, and leaves a placement at its place, with
     * its translations and titles.
     *
     * @return Node the placement
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not share the block
     * @throws ValidationFailedException when the block cannot be shared
     */
    public function share(Actor $actor, Node $block, ?string $title = null, ?Node $container = null, ?string $nodeType = null): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->planShare($actor, $block, $title, $container, $nodeType)[0]->throwIfInvalid($block);

        return $this->transactionRunner->run(function () use ($actor, $block, $title, $container, $nodeType): Node {
            $this->lock($block);
            [$result, $field, $container] = $this->planShare($actor, $block, $title, $container, $nodeType);
            $result->throwIfInvalid($block);
            if (null === $field || null === $container) {
                throw new \LogicException('A block that can be shared has a field and a container.');
            }

            $sources = self::sources($block);
            $placement = $this->createPlacement($actor, $this->replacementInput($field, $sources, $block), $field, $block, $sources);
            // It shows the titles of the block: as protected as the block.
            $this->carryRealms($block, $placement);
            $this->nodeMover->move($actor, $block, self::lastUnder($container));
            if (null !== $title) {
                $this->nodesSourcesUpdater->update($actor, $sources[0], self::titleInput($title));
            }

            return $placement;
        });
    }

    /**
     * The actor must be granted DUPLICATE on the shared block, CREATE on the parent of the placement, EDIT_CONTENT and
     * DELETE on the placement, and EDIT_STATUS on it when the copy is not a draft with the visibility of the shared block.
     *
     * @throws AccessDeniedException when the actor may not unpack the placement
     */
    public function checkUnpack(Actor $actor, Node $placement): CheckResult
    {
        return $this->planUnpack($actor, $placement)[0];
    }

    /**
     * Replaces a placement, moved to the trash, by a copy of its shared block with its descendants. The copy is a draft
     * when the shared block is not published: unpacking never publishes contents.
     *
     * @return Node the copy
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not unpack the placement
     * @throws ValidationFailedException when the node is not the placement of one shared block, or one of them is locked
     */
    public function unpack(Actor $actor, Node $placement): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->planUnpack($actor, $placement)[0]->throwIfInvalid($placement);

        return $this->transactionRunner->run(function () use ($actor, $placement): Node {
            $this->lock($placement);
            [$result, $block] = $this->planUnpack($actor, $placement);
            $result->throwIfInvalid($placement);
            if (null === $block) {
                throw new \LogicException('A valid placement has a shared block.');
            }

            $copy = $this->nodeDuplicator->duplicate($actor, $block, new LeafMoveInput($placement->getParent(), before: $placement));
            $copy->setStatus(self::copyStatus($placement, $block))->setVisible($placement->isVisible());
            self::restrictPublication($copy, $placement);
            $this->manager()->flush();
            $this->carryRealms($placement, $copy);
            foreach ($copy->getNodeSources() as $source) {
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($source));
            }
            $this->transitioner->apply($actor, $placement, 'delete', true);

            return $copy;
        });
    }

    /**
     * The actor must be granted EDIT_CONTENT and DELETE on the shared block, on every placement, and on their
     * descendants. Changes are the node statuses, by `nodes/{id}/status`.
     *
     * @throws AccessDeniedException when the actor may not delete one of the nodes: neither which one nor how many
     */
    public function checkDelete(Actor $actor, Node $block): CheckResult
    {
        return $this->planDelete($actor, $block)[0];
    }

    /**
     * Moves a shared block, its placements and their descendants to the trash. A locked placement refuses the whole.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete one of the nodes
     * @throws ValidationFailedException when the shared block or a placement is locked or already deleted
     */
    public function delete(Actor $actor, Node $block): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $placements] = $this->planDelete($actor, $block);
        $result->throwIfInvalid($block);
        $this->transitioner->applyMany($actor, [$block, ...$placements], 'delete', true);
    }

    /**
     * @return array{CheckResult, NodeTypeField|null, list<NodesSources>} the check result, the field referencing the
     *                                                                    shared block and the shared block node-sources
     *                                                                    to place
     */
    private function planPlace(Actor $actor, Node $parent, SharedBlockPlacementInput $input): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::CREATE, $parent);
        $block = $input->block;
        if (null === $block || !$this->isShown($actor, $block)) {
            return [self::refused($this->violation($input, 'sharedBlock', 'This value is not valid.', null)), null, []];
        }
        if ((new LeafMoveInput($parent))->createsCycle($block)) {
            return [self::refused($this->violation($input, 'sharedBlock', 'A shared block cannot be placed inside itself.', self::CYCLE_ERROR)), null, []];
        }
        if ($this->holdsPlacement($actor, $block) || $this->isInSharedBlock($actor, $parent)) {
            return [self::refused($this->violation($input, 'sharedBlock', 'A shared block cannot hold the placement of another shared block.', self::NESTED_ERROR)), null, []];
        }

        $violations = new ConstraintViolationList();
        $field = $this->placementField($actor, $parent, $block, $input->nodeType, $input, $violations);

        $parentLocales = array_map(fn (NodesSources $source) => $source->getTranslation()->getLocale(), self::sources($parent));
        $sources = [];
        foreach (self::sources($block) as $source) {
            if (\in_array($source->getTranslation()->getLocale(), $parentLocales, true)) {
                $sources[$source->getTranslation()->getLocale()] = $source;
            }
        }
        if ([] === $sources) {
            $violations->add($this->violation($input, 'locales', 'The parent node and the shared block have no translation in common.', self::NO_COMMON_TRANSLATION_ERROR));
        } elseif (null !== $input->locales) {
            foreach (array_diff($input->locales, array_keys($sources)) as $locale) {
                $violations->add($this->violation($input, 'locales', 'The parent node and the shared block are not both translated in "{{ locale }}".', self::NO_COMMON_TRANSLATION_ERROR, ['{{ locale }}' => $locale]));
            }
            $sources = array_intersect_key($sources, array_flip($input->locales));
        }
        if (null === $field || $violations->count() > 0 || [] === $sources) {
            return [new CheckResult($violations), null, []];
        }
        $sources = array_values($sources);

        return [
            $this->nodeCreator->check($actor, $this->placementInput($field, $sources, $parent, $input->title, $input->placement)),
            $field,
            $sources,
        ];
    }

    /**
     * @return array{CheckResult, NodeTypeField|null, Node|null} the check result, the field referencing the shared block
     *                                                           and the container
     */
    private function planShare(Actor $actor, Node $block, ?string $title, ?Node $container, ?string $nodeType): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::MOVE, $block);
        if ($block->isDeleted()) {
            return [self::refused($this->violation($block, 'status', 'A deleted node cannot be shared.', self::DELETED_ERROR)), null, null];
        }
        if (!$block->isDraft()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_STATUS, $block);
        }
        $parent = $block->getParent();
        if ($this->holdsPlacement($actor, $block) || $this->isInSharedBlock($actor, $parent)) {
            return [self::refused($this->violation($block, '', 'A shared block cannot hold the placement of another shared block.', self::NESTED_ERROR)), null, null];
        }

        $violations = new ConstraintViolationList();
        $field = $this->placementField($actor, $parent, $block, $nodeType, $block, $violations);
        if (null === $field) {
            return [new CheckResult($violations), null, null];
        }
        $container = $this->container($actor, $field, $container, $block, $violations);
        if (null === $container) {
            return [new CheckResult($violations), null, null];
        }
        if ($this->realmNodeInheritance->losesRealm($block, $container)) {
            $violations->add($this->violation($block, 'container', 'The block inherits a realm that its new parent does not have: add the realm to the block first.', self::REALM_ERROR));
        }

        $sources = self::sources($block);
        $results = [
            new CheckResult($violations),
            $this->nodeCreator->check($actor, $this->replacementInput($field, $sources, $block)),
            $this->nodeMover->check($actor, $block, self::lastUnder($container)),
        ];
        if (null !== $title) {
            $results[] = $this->nodesSourcesUpdater->check($actor, $sources[0], self::titleInput($title));
        }

        return [CheckResult::merge(...$results), $field, $container];
    }

    /**
     * @return array{CheckResult, Node|null} the check result and the shared block
     */
    private function planUnpack(Actor $actor, Node $placement): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::DELETE, $placement);
        $field = $this->sharedBlockField($this->nodeTypes->get($placement->getNodeTypeName()));
        $blocks = null !== $field ? $this->nodeRepository->findByNodeAndField($placement, $field) : [];
        $block = $blocks[0] ?? null;
        // One message for no block, a deleted one and one the actor may not read, which is not revealed.
        if (1 !== \count($blocks) || !$block instanceof Node || !$this->isShown($actor, $block)) {
            return [self::refused($this->violation($placement, '', 'This node is not the placement of a single shared block.', self::NOT_A_PLACEMENT_ERROR)), null];
        }
        if (NodeStatus::DRAFT !== self::copyStatus($placement, $block) || $placement->isVisible() !== $block->isVisible()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_STATUS, $placement);
        }

        // Realms of the placement are carried to the copy: a realm the placement joined itself is not lost.
        $violations = new ConstraintViolationList();
        if ($this->realmNodeInheritance->losesRealm($block, $placement->getParent(), $placement)) {
            $violations->add($this->violation($placement, '', 'The block inherits a realm that its new parent does not have: add the realm to the block first.', self::REALM_ERROR));
        }

        return [
            CheckResult::merge(
                new CheckResult($violations),
                $this->nodeDuplicator->check($actor, $block, new LeafMoveInput($placement->getParent(), before: $placement)),
                $this->transitioner->check($actor, $placement, 'delete', true),
            ),
            $block,
        ];
    }

    /**
     * @return array{CheckResult, list<Node>} the check result and the placements
     */
    private function planDelete(Actor $actor, Node $block): array
    {
        $results = [$this->transitioner->check($actor, $block, 'delete', true)];
        $placements = $this->nodesToNodesRepository->findReferrers([(int) $block->getId()], $this->resolver->getPlacementFields());
        foreach ($placements as $placement) {
            try {
                $result = $this->transitioner->check($actor, $placement, 'delete', true);
            } catch (AccessDeniedException) {
                throw new AccessDeniedException('Actor may not delete every placement of this shared block.');
            }
            $violations = new ConstraintViolationList();
            /** @var ConstraintViolationInterface $violation */
            foreach ($result->violations as $violation) {
                $violations->add(new ConstraintViolation(
                    $violation->getMessage(),
                    $violation->getMessageTemplate(),
                    $violation->getParameters(),
                    $block,
                    sprintf('placements[%s].%s', $placement->getId(), $violation->getPropertyPath()),
                    $violation->getInvalidValue(),
                    code: $violation->getCode(),
                ));
            }
            $results[] = new CheckResult($violations, $result->changes, $result->warnings);
        }

        return [CheckResult::merge(...$results), $placements];
    }

    /**
     * The field of the node-type to place the block with: the requested one, else the only one accepting the block (the
     * node reference field takes its type and the actor may view it) and allowed under the parent.
     */
    private function placementField(Actor $actor, ?Node $parent, Node $block, ?string $nodeTypeName, object $root, ConstraintViolationList $violations): ?NodeTypeField
    {
        $fields = [];
        foreach (null !== $nodeTypeName ? [$nodeTypeName] : array_keys($this->resolver->getPlacementFields()) as $name) {
            $field = $this->sharedBlockField($this->nodeTypes->get($name));
            if (
                null !== $field
                && $this->childTypePolicy->isAllowed($parent, $name)
                && $this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)
                && 0 === $this->fieldRules->validate($field, [$block], true)->count()
            ) {
                $fields[$name] = $field;
            }
        }
        if ([] === $fields) {
            $violations->add($this->violation($root, 'nodeType', 'No shared block node type accepts this block under this parent node.', self::NO_PLACEMENT_TYPE_ERROR));
        } elseif (\count($fields) > 1) {
            $violations->add($this->violation($root, 'nodeType', 'Several node types accept this block, choose one of them: {{ types }}.', self::AMBIGUOUS_PLACEMENT_TYPE_ERROR, ['{{ types }}' => implode(', ', array_keys($fields))]));
        }

        return 1 === \count($fields) ? reset($fields) : null;
    }

    private function sharedBlockField(?NodeType $nodeType): ?NodeTypeField
    {
        $sharedBlock = $nodeType?->getSharedBlock();

        return null !== $sharedBlock ? $nodeType?->getFieldByName($sharedBlock['field']) : null;
    }

    /**
     * The given container, else the only one the actor may create under.
     *
     * @throws AccessDeniedException when there are containers but the actor may not create under any of them
     */
    private function container(Actor $actor, NodeTypeField $field, ?Node $container, Node $block, ConstraintViolationList $violations): ?Node
    {
        $typeName = $this->nodeTypes->get($field->getNodeTypeName())?->getSharedBlock()['container'] ?? null;
        $containers = null !== $typeName && null !== $this->nodeTypes->get($typeName)
            ? $this->nodeRepository->findNotDeletedByNodeTypeName($typeName)
            : [];
        if ([] === $containers) {
            $violations->add($this->violation($block, 'container', 'There is no node to hold the shared blocks.', self::NO_CONTAINER_ERROR));

            return null;
        }
        if (null !== $container) {
            if (!\in_array($container, $containers, true)) {
                $violations->add($this->violation($block, 'container', 'This node does not hold shared blocks.', self::INVALID_CONTAINER_ERROR));

                return null;
            }

            return $container;
        }
        $accessible = array_values(array_filter($containers, fn (Node $node) => $this->authorizationChecker->isGranted($actor, NodeVoter::CREATE, $node)));
        if ([] === $accessible) {
            throw new AccessDeniedException('Actor may not create under a container of shared blocks.');
        }
        if (\count($accessible) > 1) {
            $violations->add($this->violation($block, 'container', 'Several nodes hold shared blocks, choose one of them.', self::AMBIGUOUS_CONTAINER_ERROR));

            return null;
        }

        return $accessible[0];
    }

    /**
     * Whether the actor may reference the block: published or readable, not deleted.
     */
    private function isShown(Actor $actor, Node $block): bool
    {
        return !$block->isDeleted() && ($block->isPublished() || $this->authorizationChecker->isGranted($actor, NodeVoter::READ, $block));
    }

    private function isPlacement(Node $node): bool
    {
        return null !== $this->nodeTypes->get($node->getNodeTypeName())?->getSharedBlock();
    }

    /**
     * Whether the block is a placement or holds one, as far as the actor may see them: neither deleted, nor unpublished
     * ones the actor may not read.
     */
    private function holdsPlacement(Actor $actor, Node $block): bool
    {
        foreach (NodeTransitionApplier::collect($block) as $node) {
            if ($this->isPlacement($node) && $this->isShown($actor, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node or one of its ancestors is a container of shared blocks or has a placement, as far as the actor
     * may read them.
     */
    private function isInSharedBlock(Actor $actor, ?Node $node): bool
    {
        $containers = $this->resolver->getContainerTypes();
        $ids = [];
        for (; null !== $node && !\in_array($node->getId(), $ids, true); $node = $node->getParent()) {
            if (!$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node)) {
                break;
            }
            if (\in_array($node->getNodeTypeName(), $containers, true)) {
                return true;
            }
            $ids[] = (int) $node->getId();
        }
        foreach ($this->nodesToNodesRepository->findReferrers($ids, $this->resolver->getPlacementFields()) as $placement) {
            if ($this->authorizationChecker->isGranted($actor, NodeVoter::READ, $placement)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes a new node as protected as another one: it joins the realms the other one joined itself and, as NONE, the
     * ones the other one inherits and its own parent does not pass down. The realm nodes their descendants inherit are
     * written by the same flush (RealmNodeInheritanceListener), so in the current transaction.
     */
    private function carryRealms(Node $from, Node $to): void
    {
        $manager = $this->manager();
        // AUTO realm nodes may be stale: moved nodes are cleaned after the commit.
        $inheritedFrom = $this->realmNodeInheritance->inheritedRealmIds($from);
        $inheritedTo = $this->realmNodeInheritance->inheritedRealmIds($to);
        $held = [];
        foreach ($this->realmNodeRepository->findByNode($to) as $realmNode) {
            $held[(int) $realmNode->getRealm()->getId()] = $realmNode;
        }
        $joined = [];
        foreach ($this->realmNodeRepository->findByNode($from) as $realmNode) {
            $realmId = (int) $realmNode->getRealm()->getId();
            $type = $realmNode->getInheritanceType();
            $existing = $held[$realmId] ?? null;
            if (RealmInterface::INHERITANCE_AUTO === $type) {
                if (!isset($inheritedFrom[$realmId]) || isset($inheritedTo[$realmId])) {
                    continue;
                }
                $type = RealmInterface::INHERITANCE_NONE;
            }
            if (\in_array($existing?->getInheritanceType(), [$type, RealmInterface::INHERITANCE_ROOT], true)) {
                continue;
            }
            if (null !== $existing) {
                $manager->remove($existing);
            }
            $joined[] = (new RealmNode())->setNode($to)->setRealm($realmNode->getRealm())->setInheritanceType($type);
        }
        if ([] === $joined) {
            return;
        }
        // Removals first: a node joins a realm once.
        $manager->flush();
        foreach ($joined as $realmNode) {
            $manager->persist($realmNode);
        }
        $manager->flush();
        foreach ($joined as $realmNode) {
            $this->eventDispatcher->dispatch(new NodeJoinedRealmEvent($realmNode));
        }
    }

    /**
     * Locks a node until the end of the transaction and reads it again, for concurrent calls to run one after the other.
     * Its parent is locked first: two calls on siblings, which both write the positions of all of them, do not deadlock.
     */
    private function lock(Node $node): void
    {
        $manager = $this->manager();
        // Refreshing drops the changes not flushed yet.
        $manager->flush();
        $parent = $node->getParent();
        if ($parent instanceof Node) {
            $manager->lock($parent, LockMode::PESSIMISTIC_WRITE);
            $manager->refresh($parent);
        }
        $manager->refresh($node, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @param non-empty-list<NodesSources> $sources node-sources of the shared block
     */
    private function placementInput(NodeTypeField $field, array $sources, Node $parent, ?string $title, ?PositionPlacement $placement): NodeCreationInput
    {
        return new NodeCreationInput(
            $this->nodeTypes->get($field->getNodeTypeName()) ?? throw new \LogicException('The node-type of the field exists.'),
            $sources[0]->getTranslation(),
            $parent,
            $title ?? self::nodeTitle($sources[0]),
            placement: $placement,
        );
    }

    /**
     * The placement taking the place of the block, with its status and visibility.
     *
     * @param non-empty-list<NodesSources> $sources node-sources of the block
     */
    private function replacementInput(NodeTypeField $field, array $sources, Node $block): NodeCreationInput
    {
        return new NodeCreationInput(
            $this->nodeTypes->get($field->getNodeTypeName()) ?? throw new \LogicException('The node-type of the field exists.'),
            $sources[0]->getTranslation(),
            $block->getParent(),
            self::nodeTitle($sources[0]),
            node: (new Node())->setStatus($block->getStatus()),
            visible: $block->isVisible(),
            placement: PositionPlacement::before($block),
        );
    }

    /**
     * Creates a placement with the shared block, one node-source for each given one, then dispatches the events.
     *
     * @param non-empty-list<NodesSources> $sources node-sources of the shared block
     * @param string|null                  $title   title of every node-source, null for those of the shared block
     */
    private function createPlacement(Actor $actor, NodeCreationInput $input, NodeTypeField $field, Node $block, array $sources, ?string $title = null): Node
    {
        return $this->nodeCreator->create($actor, $input, events: function (NodesSources $first) use ($field, $block, $sources, $title): void {
            $node = $first->getNode();
            $this->relationWriter->replaceNodes($node, $field, [$block]);
            foreach ($sources as $index => $source) {
                $translation = $source->getTranslation();
                if (!$translation instanceof Translation) {
                    throw new \LogicException('Node-sources are translated in a Translation.');
                }
                $created = 0 === $index ? $first : $this->nodeTranslator->createSource($first, $translation);
                $created->setTitle($title ?? $source->getTitle());
                if (null === $title) {
                    // The title of the block is not shown before nor after the block.
                    $created->setPublishedAt($source->getPublishedAt())->setUnpublishedAt($source->getUnpublishedAt());
                }
            }
            $this->manager()->flush();

            $this->eventDispatcher->dispatch(new NodeCreatedEvent($node));
            // Reverse proxies and Solr only listen to updates.
            foreach ($node->getNodeSources() as $created) {
                $this->eventDispatcher->dispatch(new NodesSourcesCreatedEvent($created));
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($created));
            }
        })->getNode();
    }

    /**
     * @return non-empty-list<NodesSources> node-sources, the default translation one first
     */
    private static function sources(Node $node): array
    {
        $sources = array_values($node->getNodeSources()->toArray());
        usort($sources, fn (NodesSources $a, NodesSources $b) => $b->getTranslation()->isDefaultTranslation() <=> $a->getTranslation()->isDefaultTranslation());

        return [] !== $sources ? $sources : throw new \LogicException('A node has at least one node-source.');
    }

    /**
     * Title to name a new node with, null when it holds no letter nor digit.
     */
    private static function nodeTitle(NodesSources $source): ?string
    {
        $title = (string) $source->getTitle();

        return '' !== StringHandler::slugify($title) ? $title : null;
    }

    private static function titleInput(string $title): NodesSourcesInput
    {
        return new NodesSourcesInput(['title' => $title], true);
    }

    /**
     * @return LeafMoveInput<Node>
     */
    private static function lastUnder(Node $container): LeafMoveInput
    {
        return new LeafMoveInput($container, PositionPlacement::last()->resolvePosition());
    }

    /**
     * Status of the copy replacing a placement: a published placement shows nothing while its block is not published.
     */
    private static function copyStatus(Node $placement, Node $block): NodeStatus
    {
        return $placement->isPublished() && !$block->isPublished() ? NodeStatus::DRAFT : $placement->getStatus();
    }

    /**
     * Restricts the publication dates of a copy to those of the placement it replaces, in each translation of the latter:
     * the copy is published when both were.
     */
    private static function restrictPublication(Node $copy, Node $placement): void
    {
        foreach ($placement->getNodeSources() as $source) {
            $copied = $copy->getNodeSourcesByTranslation($source->getTranslation())->first();
            if (!$copied instanceof NodesSources) {
                continue;
            }
            // Without publication date, a node-source is not published.
            $published = [$copied->getPublishedAt(), $source->getPublishedAt()];
            $copied->setPublishedAt(\in_array(null, $published, true) ? null : max($published));
            $unpublished = array_filter([$copied->getUnpublishedAt(), $source->getUnpublishedAt()]);
            $copied->setUnpublishedAt([] === $unpublished ? null : min($unpublished));
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->managerRegistry->getManagerForClass(Node::class);

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('No entity manager for nodes.');
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(object $root, string $path, string $message, ?string $code, array $parameters = []): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters, 'validators'), $message, $parameters, $root, $path, null, code: $code);
    }

    private static function refused(ConstraintViolation $violation): CheckResult
    {
        return new CheckResult(new ConstraintViolationList([$violation]));
    }
}
