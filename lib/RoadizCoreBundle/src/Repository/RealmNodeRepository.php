<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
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
     * Realm nodes of these nodes, as scalars (no entity hydrated), optionally for one realm only.
     *
     * @param array<int|string|null> $nodeIds
     *
     * @return list<array{id: int, nodeId: int, realmId: int, inheritanceType: string, behaviour: string, realmName: string}>
     */
    public function findInheritanceRowsByNodeIds(array $nodeIds, int|string|null $realmId = null): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_filter($nodeIds)), 1000) as $chunk) {
            $qb = $this->createQueryBuilder('rn')
                ->select(
                    'rn.id AS id',
                    'IDENTITY(rn.node) AS nodeId',
                    'r.id AS realmId',
                    'rn.inheritanceType AS inheritanceType',
                    'r.behaviour AS behaviour',
                    'r.name AS realmName'
                )
                ->innerJoin('rn.realm', 'r');
            $qb->andWhere($qb->expr()->in('rn.node', ':nodeIds'))->setParameter('nodeIds', $chunk);
            if (null !== $realmId) {
                $qb->andWhere($qb->expr()->eq('rn.realm', ':realmId'))->setParameter('realmId', $realmId);
            }
            foreach ($qb->getQuery()->getScalarResult() as $row) {
                $rows[] = [
                    'id' => (int) $row['id'],
                    'nodeId' => (int) $row['nodeId'],
                    'realmId' => (int) $row['realmId'],
                    'inheritanceType' => (string) $row['inheritanceType'],
                    'behaviour' => (string) $row['behaviour'],
                    'realmName' => (string) $row['realmName'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<int> ids of the nodes holding the realm, whatever their inheritance type
     */
    public function findNodeIdsByRealm(int|string $realmId): array
    {
        $rows = $this->createQueryBuilder('rn')
            ->select('IDENTITY(rn.node) AS nodeId')
            ->andWhere('rn.realm = :realmId')
            ->setParameter('realmId', $realmId)
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(fn (array $row) => (int) $row['nodeId'], $rows));
    }

    /**
     * @return list<int> ids of the nodes holding the realm with this inheritance type
     */
    public function findNodeIdsByRealmAndInheritanceType(int $realmId, string $inheritanceType): array
    {
        $rows = $this->createQueryBuilder('rn')
            ->select('IDENTITY(rn.node) AS nodeId')
            ->andWhere('rn.realm = :realmId')
            ->andWhere('rn.inheritanceType = :inheritanceType')
            ->setParameter('realmId', $realmId)
            ->setParameter('inheritanceType', $inheritanceType)
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(fn (array $row) => (int) $row['nodeId'], $rows));
    }

    /**
     * Inserts an AUTO realm node for each of these nodes not already in the realm, in bulk, without entities.
     * A realm node written meanwhile by another process is kept; unlike INSERT IGNORE, other errors such as foreign
     * key ones still fail.
     *
     * @param array<int> $nodeIds
     *
     * @return int the number of realm nodes inserted
     */
    public function insertAutoRealmNodes(int $realmId, array $nodeIds): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $metadata = $this->getClassMetadata();
        $table = $metadata->getTableName();
        $nodeTable = $this->getEntityManager()->getClassMetadata(Node::class)->getTableName();
        $sql = sprintf(
            'INSERT INTO %1$s (node_id, realm_id, inheritance_type) SELECT n.id, :realmId, :auto FROM %2$s n'
            .' WHERE n.id IN (:nodeIds) ON DUPLICATE KEY UPDATE %1$s.id = %1$s.id',
            $table,
            $nodeTable
        );
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Ids come from a sequence unless the column is an identity one.
            [$idColumn, $idValue] = $metadata->isIdGeneratorSequence()
                ? ['id, ', sprintf('nextval(%s), ', $connection->quote($metadata->sequenceGeneratorDefinition['sequenceName'] ?? ''))]
                : ['', ''];
            $sql = sprintf(
                'INSERT INTO %1$s (%3$snode_id, realm_id, inheritance_type) SELECT %4$sn.id, :realmId, :auto FROM %2$s n'
                .' WHERE n.id IN (:nodeIds) ON CONFLICT (node_id, realm_id) DO NOTHING',
                $table,
                $nodeTable,
                $idColumn,
                $idValue
            );
        }
        $inserted = 0;
        foreach (array_chunk(array_values(array_unique($nodeIds)), 1000) as $chunk) {
            $inserted += (int) $connection->executeStatement(
                $sql,
                ['realmId' => $realmId, 'auto' => RealmInterface::INHERITANCE_AUTO, 'nodeIds' => $chunk],
                ['realmId' => ParameterType::INTEGER, 'nodeIds' => ArrayParameterType::INTEGER]
            );
        }

        return $inserted;
    }

    /**
     * @param array<int> $ids
     *
     * @return int the number of realm nodes deleted
     */
    public function deleteByIds(array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values($ids), 1000) as $chunk) {
            $qb = $this->createQueryBuilder('rn')->delete();
            $deleted += (int) $qb->andWhere($qb->expr()->in('rn.id', ':ids'))
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->execute();
        }

        return $deleted;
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

    /**
     * Node-source classes by discriminator value (lowercase node-type name), to build node-source IRIs from the rows
     * of findNodeSourceIdsByRealmsOrNodes() without hydrating them.
     *
     * @return array<class-string>
     */
    public function getNodeSourceClasses(): array
    {
        return $this->getEntityManager()->getClassMetadata(NodesSources::class)->discriminatorMap;
    }
}
