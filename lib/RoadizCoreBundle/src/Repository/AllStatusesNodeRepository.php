<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;

final class AllStatusesNodeRepository extends NodeRepository
{
    #[\Override]
    public function isDisplayingNotPublishedNodes(): bool
    {
        return true;
    }

    #[\Override]
    public function isDisplayingAllNodesStatuses(): bool
    {
        return true;
    }

    /**
     * @param array<int|string> $ids
     *
     * @return list<Node> the nodes with these ids, whatever their status
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('n')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('ids', array_values($ids))
            ->getQuery()
            ->getResult();
    }

    /**
     * As findByIds(), with the node-sources of the nodes in every translation.
     *
     * @param list<int> $ids
     *
     * @return array<int, Node> by id
     */
    public function findByIdsWithSources(array $ids): array
    {
        $nodes = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            /** @var Node $node */
            foreach ($this->createQueryBuilder('n')
                ->addSelect('ns', 't')
                ->leftJoin('n.nodeSources', 'ns')
                ->leftJoin('ns.translation', 't')
                ->andWhere('n.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getResult() as $node) {
                $nodes[(int) $node->getId()] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> the ids of the nodes with a node-source in the translation
     */
    public function findTranslatedIds(array $ids, int $translationId): array
    {
        $translated = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $translated[] = $this->getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT node_id FROM nodes_sources WHERE translation_id = :translation AND node_id IN (:ids)',
                ['translation' => $translationId, 'ids' => $chunk],
                ['translation' => ParameterType::INTEGER, 'ids' => ArrayParameterType::INTEGER],
            );
        }

        return array_map(intval(...), array_merge(...$translated));
    }

    /**
     * @param list<int|string>|null $ids only count deleted nodes among these ids
     */
    public function countDeleted(?array $ids = null): int
    {
        $qb = $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.status = :status')
            ->setParameter('status', NodeStatus::DELETED);
        if (null !== $ids) {
            $qb->andWhere('n.id IN (:ids)')->setParameter('ids', $ids);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Deleted nodes whose parent is not deleted: removing them with their children empties the trash.
     *
     * @param list<int|string> $excludedIds deleted roots to leave out
     *
     * @return list<Node>
     */
    public function findDeletedRoots(?int $limit = null, array $excludedIds = []): array
    {
        $qb = $this->createQueryBuilder('n')
            ->leftJoin('n.parent', 'p')
            ->andWhere('n.status = :status')
            ->andWhere('p.id IS NULL OR p.status <> :status')
            ->setParameter('status', NodeStatus::DELETED)
            ->setMaxResults($limit);
        if ([] !== $excludedIds) {
            $qb->andWhere('n.id NOT IN (:excludedIds)')->setParameter('excludedIds', $excludedIds);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * One level of the node tree, whatever the node statuses: the children of the given nodes, or the root nodes.
     *
     * @param array<int|string>|null $parentIds null for the root nodes
     *
     * @return list<array{id: int, parentId: int|null, nodeTypeName: string}>
     */
    public function findTreeLevel(?array $parentIds): array
    {
        if (null !== $parentIds && [] === $parentIds) {
            return [];
        }
        $level = [];
        foreach (null === $parentIds ? [null] : array_chunk(array_values($parentIds), 1000) as $chunk) {
            $qb = $this->createQueryBuilder('n')
                ->select('n.id AS id', 'IDENTITY(n.parent) AS parentId', 'n.nodeTypeName AS nodeTypeName');
            if (null === $chunk) {
                $qb->andWhere($qb->expr()->isNull('n.parent'));
            } else {
                $qb->andWhere($qb->expr()->in('n.parent', ':parentIds'))->setParameter('parentIds', $chunk);
            }
            foreach ($qb->getQuery()->getScalarResult() as $row) {
                $level[] = [
                    'id' => (int) $row['id'],
                    'parentId' => null === $row['parentId'] ? null : (int) $row['parentId'],
                    'nodeTypeName' => (string) $row['nodeTypeName'],
                ];
            }
        }

        return $level;
    }

    /**
     * Nodes of a node-type, deleted ones excepted.
     *
     * @return list<Node> sorted by id
     */
    public function findNotDeletedByNodeTypeName(string $nodeTypeName): array
    {
        return $this->createQueryBuilder('n')
            ->andWhere('n.nodeTypeName = :nodeTypeName')
            ->andWhere('n.status <> :deleted')
            ->setParameter('nodeTypeName', $nodeTypeName)
            ->setParameter('deleted', NodeStatus::DELETED)
            ->orderBy('n.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * Parent and node-type of the given nodes, whatever their status, missing ones omitted.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{parentId: int|null, nodeTypeName: string}> by node id
     */
    public function findParentsAndNodeTypes(array $ids): array
    {
        $nodes = [];
        foreach ($this->createQueryBuilder('n')
            ->select('n.id AS id', 'IDENTITY(n.parent) AS parentId', 'n.nodeTypeName AS nodeTypeName')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getScalarResult() as $row) {
            $nodes[(int) $row['id']] = [
                'parentId' => null === $row['parentId'] ? null : (int) $row['parentId'],
                'nodeTypeName' => (string) $row['nodeTypeName'],
            ];
        }

        return $nodes;
    }

    /**
     * What the paths of nodes are made of (see NodePathTree), without loading any entity.
     *
     * @param list<int> $ids
     * @param bool      $children whether to read the children (deleted ones excluded) of these nodes instead
     *
     * @return array<int, array{parent: int|null, nodeName: string, nodeType: string, visible: bool, home: bool, shadow: bool, aliases: array<int, list<string>>}> by node id
     */
    public function findPathNodes(array $ids, bool $children = false): array
    {
        $nodes = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $qb = $this->createQueryBuilder('n')
                ->select('n.id AS id', 'IDENTITY(n.parent) AS parentId', 'n.nodeName AS nodeName', 'n.nodeTypeName AS nodeTypeName')
                ->addSelect('n.visible AS visible', 'n.home AS home', 'n.shadow AS shadow')
                ->addSelect('IDENTITY(ns.translation) AS translationId', 'ua.alias AS alias')
                ->leftJoin('n.nodeSources', 'ns')
                ->leftJoin('ns.urlAliases', 'ua')
                ->setParameter('ids', $chunk)
                ->addOrderBy('n.position', 'ASC')
                ->addOrderBy('n.id', 'ASC')
                ->addOrderBy('ns.id', 'ASC')
                ->addOrderBy('ua.id', 'ASC');
            if ($children) {
                $qb->andWhere('n.parent IN (:ids)')
                    ->andWhere('n.status <= :archived')
                    ->setParameter('archived', NodeStatus::ARCHIVED->value);
            } else {
                $qb->andWhere('n.id IN (:ids)');
            }
            // Without this hint, every node-source table is joined.
            foreach ($qb->getQuery()->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)->getScalarResult() as $row) {
                $id = (int) $row['id'];
                $nodes[$id] ??= [
                    'parent' => null === $row['parentId'] ? null : (int) $row['parentId'],
                    'nodeName' => (string) $row['nodeName'],
                    'nodeType' => (string) $row['nodeTypeName'],
                    'visible' => (bool) $row['visible'],
                    'home' => (bool) $row['home'],
                    'shadow' => (bool) $row['shadow'],
                    'aliases' => [],
                ];
                if (null !== $row['translationId']) {
                    $nodes[$id]['aliases'][(int) $row['translationId']] ??= [];
                    if (null !== $row['alias']) {
                        $nodes[$id]['aliases'][(int) $row['translationId']][] = (string) $row['alias'];
                    }
                }
            }
        }

        return $nodes;
    }

    /**
     * Blocks under a node (see PageBlockResolver), whatever their status, deleted ones excluded.
     *
     * @param list<string> $blockTypes
     *
     * @return list<int> sorted
     */
    public function findPageBlockIds(int $nodeId, array $blockTypes): array
    {
        return array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            self::pageBlocksSql('p.id = :node', 'INNER JOIN nodes b ON b.parent_node_id = p.id AND b.status <> :deleted')
                .' SELECT DISTINCT block_id FROM page_blocks WHERE block_id <> :node ORDER BY block_id',
            ['node' => $nodeId, 'deleted' => NodeStatus::DELETED->value, 'blockTypes' => ['', ...$blockTypes]],
            ['node' => ParameterType::INTEGER, 'deleted' => ParameterType::INTEGER, 'blockTypes' => ArrayParameterType::STRING],
        ));
    }

    /**
     * Blocks under the nodes, whatever their status, deleted ones excluded, with a node-source in the
     * translation (when given) or in the default one, as the blocks they are nested in.
     *
     * @param list<int>    $nodeIds
     * @param list<string> $blockTypes
     *
     * @return list<int> sorted
     */
    public function findTranslatablePageBlockIds(array $nodeIds, ?int $translationId, array $blockTypes): array
    {
        if ([] === $nodeIds) {
            return [];
        }

        return array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            self::pageBlocksSql('p.id IN (:nodes)', 'INNER JOIN nodes b ON b.parent_node_id = p.id AND b.status <> :deleted
                INNER JOIN nodes_sources bs ON bs.node_id = b.id
                INNER JOIN translations bt ON bt.id = bs.translation_id AND (bt.default_translation = true OR bt.id = :translation)')
                .' SELECT DISTINCT block_id FROM page_blocks ORDER BY block_id',
            ['nodes' => $nodeIds, 'translation' => $translationId ?? 0, 'deleted' => NodeStatus::DELETED->value, 'blockTypes' => ['', ...$blockTypes]],
            ['nodes' => ArrayParameterType::INTEGER, 'translation' => ParameterType::INTEGER, 'deleted' => ParameterType::INTEGER, 'blockTypes' => ArrayParameterType::STRING],
        ));
    }

    /**
     * State of the nodes in every translation (see PageBlockResolver), without loading any entity.
     *
     * @param list<int>    $nodeIds
     * @param list<string> $pageTypes
     * @param list<string> $blockTypes
     *
     * @return array<int, array<string, NodeTranslationState>> state by locale (sorted) by node id
     */
    public function findTranslationStates(array $nodeIds, array $pageTypes, array $blockTypes): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        [$parameters, $types] = self::shownBlocksParameters($pageTypes, $blockTypes);
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            self::pageBlocksSql('p.id IN (:nodes) AND p.nodetype_name IN (:pageTypes)', self::shownBlocksJoin()).'
            SELECT n.id AS node_id, t.locale AS locale, CASE WHEN ns.id IS NULL THEN 1 ELSE 0 END AS missing, CASE WHEN gaps.page_id IS NULL THEN 0 ELSE 1 END AS gap
            FROM nodes n
            CROSS JOIN translations t
            LEFT JOIN nodes_sources ns ON ns.node_id = n.id AND ns.translation_id = t.id
            LEFT JOIN (
                SELECT DISTINCT pb.page_id, gt.id AS translation_id
                FROM page_blocks pb
                CROSS JOIN translations gt
                LEFT JOIN nodes_sources gs ON gs.node_id = pb.block_id AND gs.translation_id = gt.id
                WHERE gs.id IS NULL
            ) gaps ON gaps.page_id = n.id AND gaps.translation_id = t.id
            WHERE n.id IN (:nodes)
            ORDER BY n.id, t.locale',
            ['nodes' => $nodeIds] + $parameters,
            ['nodes' => ArrayParameterType::INTEGER] + $types,
        );

        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['node_id']][(string) $row['locale']] = match (true) {
                1 === (int) $row['missing'] => NodeTranslationState::MISSING,
                1 === (int) $row['gap'] => NodeTranslationState::PARTIAL,
                default => NodeTranslationState::COMPLETE,
            };
        }

        return $states;
    }

    /**
     * Nodes of the site partially translated (see PageBlockResolver), without loading any entity.
     *
     * @param list<string> $pageTypes
     * @param list<string> $blockTypes
     *
     * @return list<int>
     */
    public function findPartiallyTranslatedIds(int $translationId, array $pageTypes, array $blockTypes): array
    {
        [$parameters, $types] = self::shownBlocksParameters($pageTypes, $blockTypes);

        return array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            self::pageBlocksSql('p.nodetype_name IN (:pageTypes)', self::shownBlocksJoin()).'
            SELECT DISTINCT pb.page_id
            FROM page_blocks pb
            INNER JOIN nodes_sources ps ON ps.node_id = pb.page_id AND ps.translation_id = :translation
            LEFT JOIN nodes_sources gs ON gs.node_id = pb.block_id AND gs.translation_id = :translation
            WHERE gs.id IS NULL',
            ['translation' => $translationId] + $parameters,
            ['translation' => ParameterType::INTEGER] + $types,
        ));
    }

    /**
     * Common table expression `page_blocks (page_id, block_id)`: the blocks of the pages `p`, at any level. `UNION`
     * drops the pairs already found: a cycle of parents in the database ends.
     *
     * @param string $pages  condition on `p`
     * @param string $blocks join of the children `b` of `p`, their node-type and the `hideChildren` flag excepted
     */
    private static function pageBlocksSql(string $pages, string $blocks): string
    {
        $where = 'p.hide_children = false AND b.nodetype_name IN (:blockTypes)';

        return \sprintf(
            'WITH RECURSIVE page_blocks (page_id, block_id) AS (
                SELECT p.id, b.id FROM nodes p %1$s WHERE %2$s AND %3$s
                UNION
                SELECT pb.page_id, b.id FROM page_blocks pb INNER JOIN nodes p ON p.id = pb.block_id %1$s WHERE %3$s
            )',
            $blocks,
            $pages,
            $where,
        );
    }

    /**
     * Blocks shown in the default translation: visible, and published as PublicationWindow.
     */
    private static function shownBlocksJoin(): string
    {
        return 'INNER JOIN nodes b ON b.parent_node_id = p.id AND b.status = :published AND b.visible = true
            INNER JOIN nodes_sources bs ON bs.node_id = b.id AND bs.published_at <= :now AND (bs.unpublished_at IS NULL OR bs.unpublished_at > :now)
            INNER JOIN translations bt ON bt.id = bs.translation_id AND bt.default_translation = true';
    }

    /**
     * @param list<string> $pageTypes
     * @param list<string> $blockTypes
     *
     * @return array{array<string, mixed>, array<string, ArrayParameterType|ParameterType|string>}
     */
    private static function shownBlocksParameters(array $pageTypes, array $blockTypes): array
    {
        // An empty IN () would be invalid SQL: no node-type has an empty name.
        return [
            ['pageTypes' => ['', ...$pageTypes], 'blockTypes' => ['', ...$blockTypes], 'published' => NodeStatus::PUBLISHED->value, 'now' => new \DateTime()],
            ['pageTypes' => ArrayParameterType::STRING, 'blockTypes' => ArrayParameterType::STRING, 'published' => ParameterType::INTEGER, 'now' => Types::DATETIME_MUTABLE],
        ];
    }
}
