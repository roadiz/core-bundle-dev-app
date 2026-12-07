<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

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
}
