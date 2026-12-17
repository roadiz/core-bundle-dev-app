<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @method RealmNode|null findOneByName(string $name)
 * @method RealmNode|null find($id, $lockMode = null, $lockVersion = null)
 * @method RealmNode|null findOneBy(array $criteria, array $orderBy = null)
 * @method RealmNode[]    findAll()
 * @method RealmNode[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends EntityRepository<RealmNode>
 */
final class RealmNodeRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, RealmNode::class, $dispatcher);
    }

    /**
     * @return list<RealmNode> the realms a node joined, inherited ones included
     */
    public function findByNode(Node $node): array
    {
        return $this->createQueryBuilder('rn')
            ->innerJoin('rn.realm', 'r')
            ->addSelect('r')
            ->andWhere('rn.node = :node')
            ->setParameter('node', $node)
            ->addOrderBy('rn.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByNodeIdsAndRealmId(array $nodeIds, int|string $realmId): array
    {
        $nodeIds = array_filter($nodeIds);
        if (empty($nodeIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('rn');
        $qb->andWhere($qb->expr()->in('rn.node', ':nodeIds'))
            ->andWhere($qb->expr()->eq('rn.realm', ':realmId'))
            ->setParameter('nodeIds', $nodeIds)
            ->setParameter('realmId', $realmId);

        return $qb->getQuery()->getResult();
    }

    /**
     * Ids and node-type names of the node-sources of the given nodes and of the nodes of the given realms, as scalars
     * (no entity hydrated), in one query.
     *
     * @param array<int|string> $realmIds
     * @param array<int|string> $nodeIds
     *
     * @return list<array{id: int, nodeTypeName: string}>
     */
    public function findNodeSourceIdsByRealmsOrNodes(array $realmIds, array $nodeIds): array
    {
        if ([] === $realmIds && [] === $nodeIds) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('ns.id AS id', 'n.nodeTypeName AS nodeTypeName')
            ->from(NodesSources::class, 'ns')
            ->innerJoin('ns.node', 'n');
        $conditions = [];
        if ([] !== $nodeIds) {
            $conditions[] = $qb->expr()->in('ns.node', ':nodeIds');
            $qb->setParameter('nodeIds', array_values($nodeIds));
        }
        if ([] !== $realmIds) {
            $conditions[] = $qb->expr()->in(
                'ns.node',
                sprintf('SELECT IDENTITY(rn.node) FROM %s rn WHERE rn.realm IN (:realmIds)', RealmNode::class)
            );
            $qb->setParameter('realmIds', array_values($realmIds));
        }
        $qb->andWhere($qb->expr()->orX(...$conditions));

        return array_values(array_map(
            fn (array $row) => ['id' => (int) $row['id'], 'nodeTypeName' => (string) $row['nodeTypeName']],
            $qb->getQuery()->getScalarResult()
        ));
    }
}
