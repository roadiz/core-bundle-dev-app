<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * Node queries of the administration API: every status, no realm nor publication filter (as in
 * the back-office), restricted to the actor's scope (chroot and its descendants).
 *
 * @extends ServiceEntityRepository<Node>
 */
final class AdminNodeRepository extends ServiceEntityRepository
{
    /** Sortable node fields. */
    public const array ORDER_FIELDS = ['id', 'nodeName', 'position', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Node::class);
    }

    /**
     * Sorted node list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array<int>|null $scope                 ids of the actor's chroot and its descendants, null without chroot
     * @param bool            $publishedOutsideScope whether published nodes outside the scope are kept
     *                                               (pickable references, as in the back-office explorer)
     * @param array{
     *     search?: string,
     *     nodeTypes?: list<string>,
     *     statuses?: list<NodeStatus>,
     *     parent?: int,
     *     root?: true,
     *     tags?: list<int>,
     *     nodeName?: string,
     *     id?: int,
     *     visible?: bool,
     *     locked?: bool,
     *     shadow?: bool,
     *     createdAfter?: \DateTimeImmutable,
     *     createdBefore?: \DateTimeImmutable,
     *     updatedAfter?: \DateTimeImmutable,
     *     updatedBefore?: \DateTimeImmutable,
     * } $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(?array $scope, bool $publishedOutsideScope, array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('n');

        if (null !== $scope) {
            $inScope = $qb->expr()->in('n.id', ':scope');
            $qb->andWhere($publishedOutsideScope ? $qb->expr()->orX($inScope, $qb->expr()->eq('n.status', ':published')) : $inScope)
                ->setParameter('scope', $scope);
            if ($publishedOutsideScope) {
                $qb->setParameter('published', NodeStatus::PUBLISHED);
            }
        }

        if (isset($filters['statuses'])) {
            $qb->andWhere($qb->expr()->in('n.status', ':statuses'))
                ->setParameter('statuses', array_map(fn (NodeStatus $status) => $status->value, $filters['statuses']));
        } else {
            $qb->andWhere($qb->expr()->lte('n.status', ':maxStatus'))->setParameter('maxStatus', NodeStatus::ARCHIVED);
        }

        if (isset($filters['search'])) {
            $titles = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(ns.node)')
                ->from(NodesSources::class, 'ns')
                ->andWhere('LOWER(ns.title) LIKE :search');
            $qb->andWhere($qb->expr()->orX(
                'LOWER(n.nodeName) LIKE :search',
                $qb->expr()->in('n.id', $titles->getDQL()),
            ))->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }

        if (isset($filters['tags'])) {
            $tagged = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(nt.node)')
                ->from(NodesTags::class, 'nt')
                ->andWhere('IDENTITY(nt.tag) IN (:tags)');
            $qb->andWhere($qb->expr()->in('n.id', $tagged->getDQL()))->setParameter('tags', $filters['tags']);
        }

        if (isset($filters['nodeTypes'])) {
            $qb->andWhere($qb->expr()->in('n.nodeTypeName', ':nodeTypes'))->setParameter('nodeTypes', $filters['nodeTypes']);
        }

        if (isset($filters['root'])) {
            $qb->andWhere('n.parent IS NULL');
        }

        foreach ([
            'parent' => 'IDENTITY(n.parent) = :parent',
            'nodeName' => 'n.nodeName = :nodeName',
            'id' => 'n.id = :id',
            'visible' => 'n.visible = :visible',
            'locked' => 'n.locked = :locked',
            'shadow' => 'n.shadow = :shadow',
            'createdAfter' => 'n.createdAt >= :createdAfter',
            'createdBefore' => 'n.createdAt <= :createdBefore',
            'updatedAfter' => 'n.updatedAt >= :updatedAfter',
            'updatedBefore' => 'n.updatedAt <= :updatedBefore',
        ] as $filter => $condition) {
            if (isset($filters[$filter])) {
                $qb->andWhere($condition)->setParameter($filter, $filters[$filter]);
            }
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('n.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('n.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Number of children (all statuses but deleted) of each parent, inside the scope.
     *
     * @param list<int>       $parentIds
     * @param array<int>|null $scope     ids of the actor's chroot and its descendants, null without chroot
     *
     * @return array<int, int> count by parent id, parents without children omitted
     */
    public function countChildren(array $parentIds, ?array $scope): array
    {
        if ([] === $parentIds) {
            return [];
        }
        $rows = $this->createChildrenQueryBuilder($parentIds, $scope)
            ->select('IDENTITY(n.parent) AS parent', 'COUNT(n.id) AS children')
            ->groupBy('n.parent')
            ->getQuery()
            ->getScalarResult();

        return array_combine(
            array_map(fn (array $row) => (int) $row['parent'], $rows),
            array_map(fn (array $row) => (int) $row['children'], $rows),
        );
    }

    /**
     * First children (all statuses but deleted) of each given parent inside the scope, at most
     * `$perParent` per parent, with their node-sources, sorted by position then id. One ranking
     * query (window function) and one entity query, whatever the number of parents.
     *
     * @param list<int>       $parentIds
     * @param array<int>|null $scope     ids of the actor's chroot and its descendants, null without chroot
     *
     * @return list<Node>
     */
    public function findChildren(array $parentIds, ?array $scope, int $perParent): array
    {
        if ([] === $parentIds) {
            return [];
        }

        // DQL has no window function: rank the children in SQL, then load the first ones.
        $params = ['parents' => $parentIds, 'maxStatus' => NodeStatus::ARCHIVED->value, 'perParent' => $perParent];
        $types = ['parents' => ArrayParameterType::INTEGER, 'maxStatus' => ParameterType::INTEGER, 'perParent' => ParameterType::INTEGER];
        if (null !== $scope) {
            $params['scope'] = array_values($scope);
            $types['scope'] = ArrayParameterType::INTEGER;
        }
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM (
                SELECT n.id, ROW_NUMBER() OVER (PARTITION BY n.parent_node_id ORDER BY n.position, n.id) AS child_rank
                FROM nodes n
                WHERE n.parent_node_id IN (:parents) AND n.status <= :maxStatus'.(null !== $scope ? ' AND n.id IN (:scope)' : '').'
            ) ranked WHERE child_rank <= :perParent',
            $params,
            $types,
        );
        if ([] === $ids) {
            return [];
        }

        /** @var list<Node> $children */
        $children = $this->createQueryBuilder('n')
            ->addSelect('ns', 't')
            ->leftJoin('n.nodeSources', 'ns')
            ->leftJoin('ns.translation', 't')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('ids', array_map(intval(...), $ids))
            ->addOrderBy('n.position', 'ASC')
            ->addOrderBy('n.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $children;
    }

    /**
     * Number of nodes (all statuses but deleted) of each node-type inside the scope, as listed by
     * createAdminListQueryBuilder().
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by node-type name, sorted by name
     */
    public function countByNodeType(?array $scope): array
    {
        return $this->countGroupedBy($this->createAdminListQueryBuilder($scope, false, []), 'n.nodeTypeName');
    }

    /**
     * Number of nodes of each status (deleted excluded) inside the scope.
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by status label, in status order
     */
    public function countByStatus(?array $scope): array
    {
        $counts = [];
        foreach ($this->countGroupedBy($this->createAdminListQueryBuilder($scope, false, []), 'n.status') as $status => $count) {
            $counts[NodeStatus::from((int) $status)->getLabel()] = $count;
        }

        return $counts;
    }

    /**
     * Number of node-sources of each locale, of the nodes (all statuses but deleted) inside the scope.
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by locale, sorted by locale
     */
    public function countSourcesByLocale(?array $scope): array
    {
        $qb = $this->createAdminListQueryBuilder($scope, false, [])
            ->innerJoin('n.nodeSources', 'ns')
            ->innerJoin('ns.translation', 't');

        return $this->countGroupedBy($qb, 't.locale', 'ns.id');
    }

    /**
     * Stack types (node-types proposed as blocks) of the given nodes.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, list<string>> node-type names by node id
     */
    public function findStackTypeNames(array $nodeIds): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(st.node) AS node', 'st.nodeTypeName AS nodeTypeName')
            ->from(StackType::class, 'st')
            ->andWhere('IDENTITY(st.node) IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->addOrderBy('st.nodeTypeName', 'ASC')
            ->getQuery()
            ->getScalarResult();

        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['node']][] = (string) $row['nodeTypeName'];
        }

        return $names;
    }

    /**
     * @return array<string, int> count by value of `$group`, sorted by value
     */
    private function countGroupedBy(QueryBuilder $qb, string $group, string $counted = 'n.id'): array
    {
        $rows = $qb->resetDQLPart('orderBy')
            ->select($group.' AS grouped', 'COUNT('.$counted.') AS total')
            ->groupBy($group)
            ->orderBy($group, 'ASC')
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $value = $row['grouped'] instanceof \BackedEnum ? $row['grouped']->value : $row['grouped'];
            $counts[(string) $value] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<int>       $parentIds
     * @param array<int>|null $scope
     */
    private function createChildrenQueryBuilder(array $parentIds, ?array $scope): QueryBuilder
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('IDENTITY(n.parent) IN (:parents)')
            ->andWhere('n.status <= :maxStatus')
            ->setParameter('parents', $parentIds)
            ->setParameter('maxStatus', NodeStatus::ARCHIVED);
        if (null !== $scope) {
            $qb->andWhere('n.id IN (:scope)')->setParameter('scope', $scope);
        }

        return $qb;
    }
}
