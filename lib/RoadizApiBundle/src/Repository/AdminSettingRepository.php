<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;

/**
 * Setting queries of the administration API.
 *
 * @extends ServiceEntityRepository<Setting>
 *
 * @internal
 */
final class AdminSettingRepository extends ServiceEntityRepository
{
    /** Sortable setting fields: never the value. */
    public const array ORDER_FIELDS = ['id', 'name', 'type'];
    /** Sortable setting group fields. */
    public const array GROUP_ORDER_FIELDS = ['id', 'name'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Setting::class);
    }

    /**
     * Settings whose name or description contains `$search` (never their value), with their
     * group, sorted by name. SettingVoter::READ of Core only needs ROLE_ACCESS_SETTINGS: no
     * restriction here.
     *
     * @return array{list<Setting>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('sg')
            ->leftJoin('s.settingGroup', 'sg')
            ->andWhere('LOWER(s.name) LIKE :search OR LOWER(s.description) LIKE :search')
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')
            ->addOrderBy('s.name', 'ASC')
            ->addOrderBy('s.id', 'ASC');
        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Sorted setting list, with a unique tiebreaker (id) for a stable pagination. SettingVoter::READ of Core only
     * needs ROLE_ACCESS_SETTINGS (required by the listing): no restriction here. The search never reads values.
     *
     * @param array{search?: string, group?: int}               $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s');
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(s.name) LIKE :search OR LOWER(s.description) LIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        if (isset($filters['group'])) {
            $qb->andWhere('IDENTITY(s.settingGroup) = :group')->setParameter('group', $filters['group']);
        }

        return self::sort($qb, 's', $order);
    }

    /**
     * Sorted setting group list, with a unique tiebreaker (id).
     *
     * @param array{search?: string}                                  $filters
     * @param array<value-of<self::GROUP_ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminGroupListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()->select('g')->from(SettingGroup::class, 'g');
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(g.name) LIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }

        return self::sort($qb, 'g', $order);
    }

    /**
     * Setting groups matching `$search` as the `search` filter of createAdminGroupListQueryBuilder(), sorted by name.
     *
     * @return array{list<SettingGroup>, int} a page and the total
     */
    public function searchGroups(string $search, int $offset, int $limit): array
    {
        $paginator = new Paginator(
            $this->createAdminGroupListQueryBuilder(['search' => $search], ['name' => 'ASC'])
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->getQuery(),
            false,
        );

        return [iterator_to_array($paginator, false), \count($paginator)];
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
