<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber\RealmCacheInvalidationSubscriber;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;

/**
 * Writes the AUTO realm nodes a node inherits:
 * - every descendant of a node holding a realm as ROOT inherits it;
 * - non-reachable descendants (blocks) of a node in a DENY or HIDE_BLOCKS realm inherit it, whatever its inheritance
 *   type, as they are part of the node.
 *
 * A realm whose behaviour changes from or to NONE gets the realm nodes of the blocks of its nodes written or removed
 * in the same flush.
 *
 * Nodes inserted by a flush get their realm nodes as entities of the same flush. Saved nodes are walked one tree
 * level at a time (no cache), their realm nodes read as scalars and written in bulk SQL, without entities: memory
 * and queries do not grow with the number of descendants.
 * Stateless: safe in long-running workers.
 *
 * @phpstan-type Row array{id: int|null, realmId: int, inheritanceType: string, behaviour: string, realmName: string}
 * @phpstan-type RepositoryRow array{id: int, nodeId: int, realmId: int, inheritanceType: string, behaviour: string, realmName: string}
 * @phpstan-type State array{root: array<int, true>, block: array<int, true>}
 * @phpstan-type Missing array{nodeId: int, realmId: int, realmName: string}
 * @phpstan-type Result array{missing: list<Missing>, removed: list<Missing>, written: int, kept: list<int>, nodeIds: list<int>}
 */
final readonly class RealmNodeInheritance
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private RealmNodeRepository $realmNodeRepository,
        private NodeTypes $nodeTypes,
        private RealmCacheInvalidationSubscriber $realmCacheInvalidation,
    ) {
    }

    /**
     * In onFlush, writes the realm nodes nodes inherit:
     * - inserted nodes (and pasted copies) get theirs as entities of the same flush;
     * - saved descendants of moved nodes and of saved nodes joining a realm get theirs in bulk SQL, in the transaction
     *   when the flush runs in one (TransactionRunner::run()), right before it otherwise;
     * - blocks of the nodes holding a realm as NONE get theirs in bulk SQL too when the realm behaviour changes from
     *   NONE, and lose them when it changes to NONE.
     *
     * The bulk SQL does not open a transaction of its own: the unit of work gives no hook when its flush fails, so a
     * transaction opened here would stay open on the connection, in long-running workers too. If a flush outside
     * TransactionRunner::run() fails, the realm nodes written stay: they over-protect, and
     * `realms:inheritance:rebuild --prune` removes them.
     */
    public function onFlush(EntityManagerInterface $manager): void
    {
        $unitOfWork = $manager->getUnitOfWork();
        $insertions = $unitOfWork->getScheduledEntityInsertions();
        $insertedNodes = [];
        $joinedNodes = [];
        /** @var array<int, list<Row>> $scheduledRows realm nodes inserted by the flush, by node object id */
        $scheduledRows = [];
        /** @var array<int, list<Row>> $scheduledRowsById the same, by saved node id */
        $scheduledRowsById = [];
        /** @var array<int, Realm> $realms realms of these realm nodes, a negative key for those not saved yet */
        $realms = [];
        foreach ($insertions as $entity) {
            if ($entity instanceof Node) {
                $insertedNodes[spl_object_id($entity)] = $entity;
            }
        }
        $existingRows = $this->savedRealmIdsByNode($insertions, $insertedNodes);
        /** @var array<int, array<int, RealmNode>> $removedAutoRealmNodes saved AUTO realm nodes removed by the flush */
        $removedAutoRealmNodes = [];
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof RealmNode && null !== $entity->getId() && RealmInterface::INHERITANCE_AUTO === $entity->getInheritanceType()) {
                $removedAutoRealmNodes[(int) $entity->getNode()->getId()][(int) $entity->getRealm()->getId()] = $entity;
            }
        }
        foreach ($insertions as $entity) {
            if (!$entity instanceof RealmNode) {
                continue;
            }
            $node = $entity->getNode();
            if (
                RealmInterface::INHERITANCE_AUTO === $entity->getInheritanceType()
                && isset($existingRows[(int) $node->getId()][(int) $entity->getRealm()->getId()])
            ) {
                // Already inherited and written: an AUTO realm node saved again by hand would be a duplicate. When
                // the saved one is removed by the same flush, its removal is cancelled instead: inserts run before
                // deletions, the unique key would refuse the new one.
                $removed = $removedAutoRealmNodes[(int) $node->getId()][(int) $entity->getRealm()->getId()] ?? null;
                if (null !== $removed) {
                    $unitOfWork->persist($removed);
                }
                $unitOfWork->detach($entity);
                continue;
            }
            $row = self::row($entity);
            $realms[$row['realmId']] = $entity->getRealm();
            $scheduledRows[spl_object_id($node)][] = $row;
            if (!isset($insertedNodes[spl_object_id($node)])) {
                $scheduledRowsById[(int) $node->getId()][] = $row;
                $joinedNodes[] = [$node, $row['realmId']];
            }
        }
        $movedNodes = array_filter(
            $unitOfWork->getScheduledEntityUpdates(),
            fn (object $entity) => $entity instanceof Node
                && \array_key_exists('parent', $unitOfWork->getEntityChangeSet($entity))
        );
        /** @var array<int, string> $behaviours new behaviours of saved realms, not saved yet in database */
        $behaviours = [];
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Realm && null !== $entity->getId() && \array_key_exists('behaviour', $unitOfWork->getEntityChangeSet($entity))) {
                $behaviours[$entity->getId()] = $entity->getBehaviour();
            }
        }
        if ([] === $insertedNodes && [] === $joinedNodes && [] === $movedNodes && [] === $behaviours) {
            return;
        }
        $deletedIds = [];
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof RealmNode && null !== $entity->getId()) {
                $deletedIds[$entity->getId()] = true;
            }
        }

        // Realm nodes of the saved ancestors, in one query.
        $savedAncestorIds = [];
        foreach ([...array_values($insertedNodes), ...array_column($joinedNodes, 0), ...$movedNodes] as $node) {
            foreach (self::ancestors($node) as $ancestor) {
                if (null !== $ancestor->getId() && !isset($insertedNodes[spl_object_id($ancestor)])) {
                    $savedAncestorIds[$ancestor->getId()] = true;
                }
            }
        }
        $savedRows = [];
        foreach (self::withBehaviours($this->realmNodeRepository->findInheritanceRowsByNodeIds(array_keys($savedAncestorIds)), $behaviours) as $row) {
            if (!isset($deletedIds[$row['id']])) {
                $savedRows[$row['nodeId']][] = $row;
            }
        }

        $blockTypes = $this->blockNodeTypeNames();
        /** @var array<int, array{State, array<int, true>}> $memo */
        $memo = [];
        $stateOf = function (Node $node) use (&$memo, $insertedNodes, $savedRows, $scheduledRows, $blockTypes): array {
            $state = ['root' => [], 'block' => []];
            foreach ([...array_reverse(self::ancestors($node)), $node] as $lineageNode) {
                $key = spl_object_id($lineageNode);
                if (!isset($memo[$key])) {
                    $rows = $scheduledRows[$key] ?? [];
                    if (!isset($insertedNodes[$key])) {
                        $rows = [...$savedRows[(int) $lineageNode->getId()] ?? [], ...$rows];
                    }
                    $memo[$key] = $this->nodeState($state, $lineageNode->getNodeTypeName(), $rows, $blockTypes, false);
                }
                [$state] = $memo[$key];
            }

            return $memo[spl_object_id($node)];
        };
        $parentStateOf = fn (Node $node): array => null === $node->getParent()
            ? ['root' => [], 'block' => []]
            : $stateOf($node->getParent())[0];

        foreach ($insertedNodes as $key => $node) {
            $existing = array_column($scheduledRows[$key] ?? [], 'realmId', 'realmId');
            foreach (array_keys($stateOf($node)[1]) as $realmId) {
                if (!isset($existing[$realmId])) {
                    $this->scheduleRealmNode($manager, $node, $realms[$realmId] ?? null, $realmId);
                }
            }
        }

        $written = 0;
        $inserted = [];
        foreach ($movedNodes as $node) {
            $result = $this->walk(
                [self::levelItem($node)],
                [0 => $parentStateOf($node)],
                null,
                false,
                false,
                $deletedIds,
                false,
                $scheduledRowsById,
                $manager,
                $realms,
                $behaviours,
            );
            $written += $result['written'];
            array_push($inserted, ...$result['nodeIds']);
        }
        foreach ($joinedNodes as [$node, $realmId]) {
            $result = $this->walk(
                [self::levelItem($node)],
                [0 => $parentStateOf($node)],
                $realmId,
                false,
                false,
                $deletedIds,
                false,
                $scheduledRowsById,
                $manager,
                $realms,
                $behaviours,
            );
            $written += $result['written'];
            array_push($inserted, ...$result['nodeIds']);
        }
        foreach ($behaviours as $realmId => $behaviour) {
            $result = $this->onBehaviourChange($manager, $realmId, $behaviour, $behaviours);
            $written += $result['written'];
            array_push($inserted, ...$result['nodeIds']);
        }
        if ($written > 0) {
            $this->invalidateCache($inserted, flushing: true);
        }
    }

    /**
     * Blocks inherit the realms of their page only in a DENY or HIDE_BLOCKS realm: walks the subtrees of the nodes
     * holding the realm as NONE, for this realm only, to write the realm nodes of their blocks, or to remove them when
     * the realm behaviour becomes NONE. Nodes holding it as ROOT pass it down to every descendant, whatever the
     * behaviour: nothing changes under them.
     *
     * @param array<int, string> $behaviours new behaviours of saved realms
     *
     * @return array{written: int, nodeIds: list<int>} the number of realm nodes written and removed, and the ids of
     *                                                 the nodes getting or losing one
     */
    private function onBehaviourChange(EntityManagerInterface $manager, int $realmId, string $behaviour, array $behaviours): array
    {
        $prune = RealmInterface::BEHAVIOUR_NONE === $behaviour;
        $written = 0;
        $inserted = [];
        foreach ($this->realmNodeRepository->findNodeIdsByRealmAndInheritanceType($realmId, RealmInterface::INHERITANCE_NONE) as $nodeId) {
            $node = $manager->find(Node::class, $nodeId);
            if (null === $node) {
                continue;
            }
            // Pruning reads the whole subtree: blocks of a node in a NONE realm are not passed down anything.
            $result = $this->walkFrom($node, $realmId, prune: $prune, descendAll: $prune, behaviours: $behaviours);
            $written += $result['written'];
            array_push($inserted, ...$result['nodeIds']);
        }

        return ['written' => $written, 'nodeIds' => $inserted];
    }

    /**
     * Writes the realm nodes missing in the subtree of a node, for one realm or all of them.
     */
    public function apply(Node $node, int|string|null $realmId = null): int
    {
        $result = $this->walkFrom($node, $realmId, descendAll: true);
        $written = $result['written'];
        if ($written > 0) {
            $this->invalidateCache($result['nodeIds']);
        }

        return $written;
    }

    /**
     * After a node left a realm (or lost an AUTO realm node): removes the AUTO realm nodes its subtree no longer
     * inherits, and writes the ones it still inherits, for instance from a ROOT ancestor.
     *
     * @param array<int> $leavingRealmNodeIds realm nodes of the node leaving the realm, maybe not flushed yet: they
     *                                        no longer count
     */
    public function clean(Node $node, int|string $realmId, array $leavingRealmNodeIds = []): void
    {
        $result = $this->walkFrom($node, $realmId, prune: true, descendAll: true, leaving: array_fill_keys($leavingRealmNodeIds, true));
        $written = $result['written'];
        $inserted = $result['nodeIds'];
        if ([] !== $result['kept']) {
            // Still inherited: the realm node leaving the realm stays, as an AUTO one.
            $manager = $this->manager();
            foreach ($result['kept'] as $realmNodeId) {
                $realmNode = $manager->find(RealmNode::class, $realmNodeId);
                if (null === $realmNode) {
                    $written += $this->realmNodeRepository->insertAutoRealmNodes((int) $realmId, [(int) $node->getId()]);
                    $inserted[] = (int) $node->getId();
                    continue;
                }
                // Cancels its removal, if not flushed yet.
                $manager->persist($realmNode->setInheritanceType(RealmInterface::INHERITANCE_AUTO));
            }
            $manager->flush();
        }
        if ($written > 0) {
            $this->invalidateCache($inserted);
        }
    }

    /**
     * The realms a saved node inherits from its current ancestors, read from the entities. AUTO realm nodes no longer
     * inherited, not cleaned by the async messages yet, do not count.
     *
     * @return array<int, true> by realm id
     */
    public function inheritedRealmIds(Node $node): array
    {
        return $this->nodeState($this->currentState(self::ancestors($node)), $node->getNodeTypeName(), [], $this->blockNodeTypeNames(), true)[1];
    }

    /**
     * Whether a saved node or one of its descendants would leave a realm it inherits today under another parent,
     * writing nothing.
     *
     * @param Node|null $joinedLike node whose realms, inherited ones excepted, the node would also join there
     */
    public function losesRealm(Node $node, ?Node $newParent, ?Node $joinedLike = null): bool
    {
        $nodeId = (int) $node->getId();
        $joined = array_values(array_filter(
            null !== $joinedLike ? $this->realmNodeRepository->findInheritanceRowsByNodeIds([$joinedLike->getId()]) : [],
            fn (array $row) => RealmInterface::INHERITANCE_AUTO !== $row['inheritanceType'],
        ));
        $kept = [];
        foreach ($joined as $row) {
            $kept[$nodeId.':'.$row['realmId']] = true;
        }
        $lost = $this->notInherited($node, null !== $newParent ? [$newParent, ...self::ancestors($newParent)] : [], $joined);
        if ([] === $lost) {
            return false;
        }
        // Already lost where the node is, not cleaned yet.
        foreach ($this->notInherited($node, self::ancestors($node)) as $item) {
            $kept[$item['nodeId'].':'.$item['realmId']] = true;
        }

        return array_any($lost, fn (array $item) => !isset($kept[$item['nodeId'].':'.$item['realmId']]));
    }

    /**
     * The AUTO realm nodes of a node and its descendants they would not inherit under this lineage.
     *
     * @param list<Node> $lineage the parent, then its ancestors
     * @param list<Row>  $joined  realm nodes the node would also have
     *
     * @return list<Missing>
     */
    private function notInherited(Node $node, array $lineage, array $joined = []): array
    {
        return $this->walk(
            [self::levelItem($node)],
            [0 => $this->currentState($lineage)],
            null,
            prune: true,
            descendAll: true,
            leaving: [],
            dryRun: true,
            pendingRows: [(int) $node->getId() => $joined],
        )['removed'];
    }

    /**
     * What the first of these saved nodes passes down to its children, AUTO realm nodes no longer inherited excepted.
     *
     * @param list<Node> $lineage a node, then its ancestors, its parent first
     *
     * @return State
     */
    private function currentState(array $lineage): array
    {
        $rowsByNode = [];
        foreach ($this->realmNodeRepository->findInheritanceRowsByNodeIds(array_map(fn (Node $node) => $node->getId(), $lineage)) as $row) {
            $rowsByNode[$row['nodeId']][] = $row;
        }
        $blockTypes = $this->blockNodeTypeNames();
        $state = ['root' => [], 'block' => []];
        foreach (array_reverse($lineage) as $node) {
            [$state] = $this->nodeState($state, $node->getNodeTypeName(), $rowsByNode[(int) $node->getId()] ?? [], $blockTypes, true);
        }

        return $state;
    }

    /**
     * Writes every missing AUTO realm node of the whole tree, one level at a time: each statement commits on its own.
     *
     * @param bool $prune also removes the AUTO realm nodes no longer inherited
     *
     * @return array{missing: list<Missing>, removed: list<Missing>} the realm nodes written and removed, or to write
     *                                                               and to remove in dry-run
     */
    public function rebuild(bool $dryRun = false, bool $prune = false): array
    {
        $result = $this->walk($this->allStatusesNodeRepository->findTreeLevel(null), [], null, $prune, true, [], $dryRun);
        if ($result['written'] > 0) {
            $this->invalidateCache($result['nodeIds']);
        }

        return ['missing' => $result['missing'], 'removed' => $result['removed']];
    }

    /**
     * Walks the subtree of a saved node, its ancestors read from the entities (their parents may have just changed).
     *
     * @param bool               $descendAll false to skip the offspring of nodes passing no realm down: their own
     *                                       realm nodes were applied when written
     * @param array<int, true>   $leaving    ids of realm nodes leaving the realm
     * @param array<int, string> $behaviours new behaviours of realms, not saved yet in database
     *
     * @return Result
     */
    private function walkFrom(
        Node $node,
        int|string|null $realmId = null,
        bool $prune = false,
        bool $descendAll = false,
        array $leaving = [],
        array $behaviours = [],
    ): array {
        $ancestors = self::ancestors($node);
        $rowsByNode = [];
        foreach (self::withBehaviours($this->realmNodeRepository->findInheritanceRowsByNodeIds(
            array_map(fn (Node $ancestor) => $ancestor->getId(), $ancestors),
            $realmId
        ), $behaviours) as $row) {
            $rowsByNode[$row['nodeId']][] = $row;
        }

        $blockTypes = $this->blockNodeTypeNames();
        $state = ['root' => [], 'block' => []];
        foreach (array_reverse($ancestors) as $ancestor) {
            [$state] = $this->nodeState($state, $ancestor->getNodeTypeName(), $rowsByNode[(int) $ancestor->getId()] ?? [], $blockTypes, false);
        }

        return $this->walk(
            [self::levelItem($node)],
            [0 => $state],
            null === $realmId ? null : (int) $realmId,
            $prune,
            $descendAll,
            $leaving,
            false,
            behaviours: $behaviours,
        );
    }

    /**
     * Walks the tree down from a level. Per level and by chunks: one query for the realm nodes, one INSERT per realm,
     * one DELETE, one query for the children.
     *
     * @param list<array{id: int, parentId: int|null, nodeTypeName: string}> $level
     * @param array<int, State>                                              $parentStates    indexed by parent id, 0 for none
     * @param array<int, true>                                               $leaving         ids of realm nodes leaving the realm
     * @param array<int, list<Row>>                                          $pendingRows     realm nodes not flushed yet, by node id
     * @param EntityManagerInterface|null                                    $flushingManager in onFlush, to schedule realm nodes of
     *                                                                                        realms not saved yet
     * @param array<int, Realm>                                              $realms          realms not saved yet, by negative key
     * @param array<int, string>                                             $behaviours      new behaviours of realms, not saved yet
     *                                                                                        in database
     *
     * @return Result
     */
    private function walk(
        array $level,
        array $parentStates,
        ?int $realmId,
        bool $prune,
        bool $descendAll,
        array $leaving,
        bool $dryRun,
        array $pendingRows = [],
        ?EntityManagerInterface $flushingManager = null,
        array $realms = [],
        array $behaviours = [],
    ): array {
        $blockTypes = $this->blockNodeTypeNames();
        $result = ['missing' => [], 'removed' => [], 'written' => 0, 'kept' => [], 'nodeIds' => []];
        if (null !== $realmId) {
            // Other realms are not walked: their realm nodes are left as they are.
            $parentStates = array_map(fn (array $state) => [
                'root' => array_intersect_key($state['root'], [$realmId => true]),
                'block' => array_intersect_key($state['block'], [$realmId => true]),
            ], $parentStates);
        }
        /** @var array<int, string> $realmNames */
        $realmNames = [];
        /** @var array<int, true> $visited */
        $visited = [];
        while ([] !== $level) {
            // A parent cycle stored in database would walk the same nodes forever.
            $level = array_values(array_filter($level, fn (array $item) => !isset($visited[$item['id']])));
            if ([] === $level) {
                break;
            }
            $visited += array_fill_keys(array_column($level, 'id'), true);
            $rowsByNode = [];
            foreach (self::withBehaviours($this->realmNodeRepository->findInheritanceRowsByNodeIds(array_column($level, 'id'), $realmId), $behaviours) as $row) {
                $rowsByNode[$row['nodeId']][] = $row;
                $realmNames[$row['realmId']] = $row['realmName'];
            }
            foreach ($level as $item) {
                foreach ($pendingRows[$item['id']] ?? [] as $row) {
                    if (null === $realmId || $realmId === $row['realmId']) {
                        $rowsByNode[$item['id']][] = $row;
                    }
                }
            }
            $states = [];
            $toInsert = [];
            $toDelete = [];
            $deletedNodeIds = [];
            foreach ($level as $item) {
                $nodeId = $item['id'];
                $parentState = $parentStates[$item['parentId'] ?? 0] ?? ['root' => [], 'block' => []];
                $rows = $rowsByNode[$nodeId] ?? [];
                [$state, $expected] = $this->nodeState($parentState, $item['nodeTypeName'], $rows, $blockTypes, $prune, $leaving);
                if ($descendAll || [] !== $state['root'] || [] !== $state['block']) {
                    $states[$nodeId] = $state;
                }

                $existing = [];
                foreach ($rows as $row) {
                    $existing[$row['realmId']] = true;
                    $isExpected = isset($expected[$row['realmId']]);
                    if ($isExpected && isset($leaving[(int) $row['id']])) {
                        $result['kept'][] = (int) $row['id'];
                    } elseif ($prune && !$isExpected && RealmInterface::INHERITANCE_AUTO === $row['inheritanceType']) {
                        $toDelete[] = (int) $row['id'];
                        $deletedNodeIds[] = $nodeId;
                        $result['removed'][] = ['nodeId' => $nodeId, 'realmId' => $row['realmId'], 'realmName' => $row['realmName']];
                    }
                }
                foreach (array_keys($expected) as $expectedRealmId) {
                    if (!isset($existing[$expectedRealmId])) {
                        $toInsert[$expectedRealmId][] = $nodeId;
                        $result['missing'][] = [
                            'nodeId' => $nodeId,
                            'realmId' => $expectedRealmId,
                            'realmName' => $realmNames[$expectedRealmId] ?? '',
                        ];
                    }
                }
            }
            if (!$dryRun) {
                foreach ($toInsert as $insertRealmId => $nodeIds) {
                    if ($insertRealmId > 0) {
                        $result['written'] += $this->realmNodeRepository->insertAutoRealmNodes($insertRealmId, $nodeIds);
                        array_push($result['nodeIds'], ...$nodeIds);
                        continue;
                    }
                    // A realm saved by the flush in progress: its realm nodes are part of it.
                    if (null !== $flushingManager) {
                        foreach ($nodeIds as $nodeId) {
                            $node = $flushingManager->getReference(Node::class, $nodeId) ?? throw new \LogicException();
                            $this->scheduleRealmNode($flushingManager, $node, $realms[$insertRealmId] ?? null, $insertRealmId);
                        }
                    }
                }
                if ([] !== $toDelete) {
                    $result['written'] += $this->realmNodeRepository->deleteByIds($toDelete);
                    array_push($result['nodeIds'], ...$deletedNodeIds);
                }
            }
            // Only nodes passing a realm down get their children read (all of them with $descendAll): a node already
            // holding its inherited realm nodes may still pass one down to children missing it.
            $parentStates = $states;
            $level = $this->allStatusesNodeRepository->findTreeLevel(array_keys($states));
        }

        return $result;
    }

    /**
     * @param State               $parentState
     * @param list<Row>           $rows
     * @param array<string, true> $blockTypes
     * @param array<int, true>    $leaving
     *
     * @return array{State, array<int, true>} the node state for its children, and the realms it inherits
     */
    private function nodeState(
        array $parentState,
        string $nodeTypeName,
        array $rows,
        array $blockTypes,
        bool $prune,
        array $leaving = [],
    ): array {
        $expected = $parentState['root'];
        if (isset($blockTypes[$nodeTypeName])) {
            $expected += $parentState['block'];
        }
        $root = $parentState['root'];
        $in = $expected;
        $block = $expected;
        foreach ($rows as $row) {
            if (null !== $row['id'] && isset($leaving[$row['id']])) {
                continue;
            }
            $rowRealmId = $row['realmId'];
            if (RealmInterface::INHERITANCE_ROOT === $row['inheritanceType']) {
                $root[$rowRealmId] = true;
            }
            // An AUTO realm node no longer inherited is removed when cleaning: it does not count.
            if ($prune && RealmInterface::INHERITANCE_AUTO === $row['inheritanceType'] && !isset($expected[$rowRealmId])) {
                continue;
            }
            $in[$rowRealmId] = true;
            if (\in_array($row['behaviour'], [RealmInterface::BEHAVIOUR_DENY, RealmInterface::BEHAVIOUR_HIDE_BLOCKS], true)) {
                $block[$rowRealmId] = true;
            }
        }
        /*
         * Blocks inherit the realms of the node in a DENY or HIDE_BLOCKS realm. Inherited realms are passed down
         * whatever their behaviour: through ROOT ones every descendant already inherits them, and block ones were
         * checked on the node they come from.
         */
        $block = array_diff_key(array_intersect_key($block, $in), $root);

        return [['root' => $root, 'block' => $block], $expected];
    }

    /**
     * @param array<object>    $insertions
     * @param array<int, Node> $insertedNodes
     *
     * @return array<int, array<int, true>> realms of the saved realm nodes of the saved nodes getting a realm node
     */
    private function savedRealmIdsByNode(array $insertions, array $insertedNodes): array
    {
        $nodeIds = [];
        foreach ($insertions as $entity) {
            if ($entity instanceof RealmNode && !isset($insertedNodes[spl_object_id($entity->getNode())])) {
                $nodeIds[] = $entity->getNode()->getId();
            }
        }
        $realmIds = [];
        foreach ($this->realmNodeRepository->findInheritanceRowsByNodeIds($nodeIds) as $row) {
            $realmIds[$row['nodeId']][$row['realmId']] = true;
        }

        return $realmIds;
    }

    private function scheduleRealmNode(EntityManagerInterface $manager, Node $node, ?Realm $realm, int $realmId): void
    {
        $realmNode = (new RealmNode())
            ->setNode($node)
            ->setRealm($realm ?? $manager->getReference(Realm::class, $realmId) ?? throw new \LogicException())
            ->setInheritanceType(RealmInterface::INHERITANCE_AUTO);
        $manager->persist($realmNode);
        $manager->getUnitOfWork()->computeChangeSet($manager->getClassMetadata(RealmNode::class), $realmNode);
    }

    /**
     * @return list<Node> the node ancestors, its parent first, from the entities; a parent cycle stored in database
     *                    stops the lineage
     */
    private static function ancestors(Node $node): array
    {
        $ancestors = [];
        $visited = [spl_object_id($node) => true];
        for ($ancestor = $node->getParent(); $ancestor instanceof Node && !isset($visited[spl_object_id($ancestor)]); $ancestor = $ancestor->getParent()) {
            $visited[spl_object_id($ancestor)] = true;
            $ancestors[] = $ancestor;
        }

        return $ancestors;
    }

    /**
     * @return array{id: int, parentId: int|null, nodeTypeName: string}
     */
    private static function levelItem(Node $node): array
    {
        return ['id' => (int) $node->getId(), 'parentId' => null, 'nodeTypeName' => $node->getNodeTypeName()];
    }

    /**
     * @param list<RepositoryRow> $rows
     * @param array<int, string>  $behaviours
     *
     * @return list<RepositoryRow>
     */
    private static function withBehaviours(array $rows, array $behaviours): array
    {
        if ([] === $behaviours) {
            return $rows;
        }
        foreach ($rows as $key => $row) {
            if (isset($behaviours[$row['realmId']])) {
                $rows[$key]['behaviour'] = $behaviours[$row['realmId']];
            }
        }

        return $rows;
    }

    /**
     * @return Row
     */
    private static function row(RealmNode $realmNode): array
    {
        $realm = $realmNode->getRealm();

        return [
            'id' => $realmNode->getId(),
            'realmId' => $realm->getId() ?? -spl_object_id($realm),
            'inheritanceType' => $realmNode->getInheritanceType(),
            'behaviour' => $realm->getBehaviour(),
            'realmName' => (string) $realm->getName(),
        ];
    }

    /**
     * @return array<string, true>
     */
    private function blockNodeTypeNames(): array
    {
        return array_fill_keys(array_map(
            fn (NodeType $nodeType) => $nodeType->getName(),
            $this->nodeTypes->allReachable(false)
        ), true);
    }

    /**
     * Bulk writes raise no Doctrine event: realm decisions are invalidated, public responses of the nodes getting or
     * losing a realm node purged, and these nodes reported (search index), after the flush when in one.
     *
     * @param list<int> $nodeIds
     */
    private function invalidateCache(array $nodeIds, bool $flushing = false): void
    {
        $this->realmCacheInvalidation->purgeNodes($nodeIds, $flushing);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->managerRegistry->getManagerForClass(RealmNode::class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('No entity manager for realm nodes.');
        }

        return $manager;
    }
}
