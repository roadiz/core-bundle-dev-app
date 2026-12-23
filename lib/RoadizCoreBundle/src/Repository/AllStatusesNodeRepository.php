<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\Query;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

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
}
