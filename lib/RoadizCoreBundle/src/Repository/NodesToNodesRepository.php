<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<NodesToNodes>
 */
final class NodesToNodesRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, NodesToNodes::class, $dispatcher);
    }

    public function getLatestPositionForFieldName(Node $node, string $fieldName): int
    {
        $query = $this->getEntityManager()->createQuery('
            SELECT MAX(ntn.position) FROM RZ\Roadiz\CoreBundle\Entity\NodesToNodes ntn
            WHERE ntn.nodeA = :nodeA AND ntn.fieldName = :fieldName')
                    ->setParameter('nodeA', $node)
                    ->setParameter('fieldName', $fieldName);

        $latestPosition = $query->getSingleScalarResult();

        return is_numeric($latestPosition) ? (int) $latestPosition : 0;
    }

    /**
     * References to the node from the node reference fields of other nodes, with their referencing node, sorted by
     * node-type and field name.
     *
     * @return list<NodesToNodes>
     */
    public function findReferencesToNode(Node $node): array
    {
        return $this->createQueryBuilder('ntn')
            ->addSelect('a')
            ->innerJoin('ntn.nodeA', 'a')
            ->andWhere('ntn.nodeB = :node')
            ->orderBy('a.nodeTypeName')
            ->addOrderBy('ntn.fieldName')
            ->setParameter('node', $node)
            ->getQuery()
            ->getResult();
    }

    /**
     * Published nodes referencing one of the nodes in the given field of their node-type.
     *
     * @param non-empty-list<int>             $nodeIds
     * @param non-empty-array<string, string> $fields  field name by referencing node-type name
     *
     * @return list<int> distinct ids of the referencing nodes, sorted
     */
    public function findPublishedReferrerIds(array $nodeIds, array $fields, int $limit): array
    {
        $qb = $this->createQueryBuilder('ntn')
            ->select('DISTINCT a.id AS id')
            ->innerJoin('ntn.nodeA', 'a')
            ->andWhere('IDENTITY(ntn.nodeB) IN (:nodes)')
            ->andWhere('a.status = :published')
            ->setParameter('nodes', $nodeIds)
            ->setParameter('published', NodeStatus::PUBLISHED)
            ->orderBy('a.id')
            ->setMaxResults($limit);
        $this->restrictToFields($qb, $fields);

        return array_values(array_map(intval(...), $qb->getQuery()->getSingleColumnResult()));
    }

    /**
     * Nodes, deleted ones excepted, referencing one of the nodes in the given field of their node-type.
     *
     * @param list<int>             $nodeIds
     * @param array<string, string> $fields  field name by referencing node-type name
     *
     * @return list<Node> distinct referencing nodes, sorted by id
     */
    public function findReferrers(array $nodeIds, array $fields): array
    {
        if ([] === $nodeIds || [] === $fields) {
            return [];
        }
        $qb = $this->createQueryBuilder('ntn')
            ->addSelect('a')
            ->innerJoin('ntn.nodeA', 'a')
            ->andWhere('IDENTITY(ntn.nodeB) IN (:nodes)')
            ->andWhere('a.status <> :deleted')
            ->setParameter('nodes', $nodeIds)
            ->setParameter('deleted', NodeStatus::DELETED)
            ->orderBy('a.id');
        $this->restrictToFields($qb, $fields);

        $referrers = [];
        /** @var NodesToNodes $reference */
        foreach ($qb->getQuery()->getResult() as $reference) {
            $referrers[(int) $reference->getNodeA()->getId()] = $reference->getNodeA();
        }

        return array_values($referrers);
    }

    /**
     * @param non-empty-array<string, string> $fields field name by referencing node-type name
     */
    private function restrictToFields(QueryBuilder $qb, array $fields): void
    {
        $conditions = [];
        foreach (array_keys($fields) as $index => $nodeType) {
            $conditions[] = \sprintf('(a.nodeTypeName = :type%1$d AND ntn.fieldName = :field%1$d)', $index);
            $qb->setParameter('type'.$index, $nodeType)->setParameter('field'.$index, $fields[$nodeType]);
        }
        $qb->andWhere(implode(' OR ', $conditions));
    }
}
