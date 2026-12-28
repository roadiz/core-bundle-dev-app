<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * User group queries of the administration API. GroupVoter::READ of Core only needs ROLE_ACCESS_GROUPS (required by
 * the operations): no restriction here.
 *
 * @extends ServiceEntityRepository<Group>
 *
 * @internal
 */
final class AdminGroupRepository extends ServiceEntityRepository
{
    /** Sortable group fields. */
    public const array ORDER_FIELDS = ['id', 'name'];
    /** Sortable member fields. */
    public const array MEMBER_ORDER_FIELDS = ['id', 'username'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Group::class);
    }

    /**
     * Sorted group list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array{search?: string}                            $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('g');
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(g.name) LIKE :search')->setParameter('search', self::like($filters['search']));
        }

        return self::sort($qb, 'g', $order);
    }

    /**
     * Groups matching `$search` as the `search` filter of createAdminListQueryBuilder(), sorted by name.
     *
     * @return array{list<Group>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $paginator = new Paginator(
            $this->createAdminListQueryBuilder(['search' => $search], ['name' => 'ASC'])
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->getQuery(),
            false,
        );

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Members of a group, as stored, sorted by username then id by default.
     *
     * @param array{search?: string}                                   $filters
     * @param array<value-of<self::MEMBER_ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminMemberListQueryBuilder(Group $group, array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->innerJoin('u.groups', 'mg')
            ->andWhere('mg.id = :group')
            ->setParameter('group', $group->getId());
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(u.username) LIKE :search')->setParameter('search', self::like($filters['search']));
        }

        return self::sort($qb, 'u', [] !== $order ? $order : ['username' => 'ASC']);
    }

    private static function like(string $search): string
    {
        return '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
    }

    /**
     * @param array<string, 'ASC'|'DESC'> $order
     */
    private static function sort(QueryBuilder $qb, string $alias, array $order): QueryBuilder
    {
        foreach ($order as $field => $direction) {
            $qb->addOrderBy($alias.'.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy($alias.'.id', 'ASC');
        }

        return $qb;
    }
}
