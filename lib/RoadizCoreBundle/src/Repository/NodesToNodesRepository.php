<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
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
}
