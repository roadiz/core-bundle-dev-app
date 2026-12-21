<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * User queries of the administration API.
 *
 * @extends ServiceEntityRepository<User>
 */
final class AdminUserRepository extends ServiceEntityRepository
{
    /** Sortable user fields. */
    public const array ORDER_FIELDS = ['id', 'username', 'email', 'lastLogin', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Users whose username, email, public, first or last name contains `$search`, most recently
     * updated first, restricted as UserVoter::VIEW for a user granted ROLE_ACCESS_USERS.
     *
     * @param bool           $withSuperAdmins whether users holding ROLE_SUPERADMIN (directly or
     *                                        through a group) are included
     * @param list<int>|null $chrootScope     node ids the user chroot must be in, null for any user
     *
     * @return array{list<User>, int} a page and the total
     */
    public function search(string $search, bool $withSuperAdmins, ?array $chrootScope, int $offset, int $limit): array
    {
        $qb = $this->createViewableQueryBuilder($withSuperAdmins, $chrootScope);
        $this->whereContains($qb, $search);
        $qb->addOrderBy('u.updatedAt', 'DESC')
            ->addOrderBy('u.id', 'ASC');

        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Sorted user list, restricted as UserVoter::VIEW (see search()), with a unique tiebreaker (id) for a stable
     * pagination, chroots fetched (groups are lazy: a to-many fetch join would break the page limit). Sorted by
     * username by default, as the back-office list.
     *
     * @param array{search?: string, enabled?: bool, group?: int} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>   $order
     * @param list<int>|null                                      $chrootScope
     */
    public function createAdminListQueryBuilder(array $filters, array $order, bool $withSuperAdmins, ?array $chrootScope): QueryBuilder
    {
        $qb = $this->createViewableQueryBuilder($withSuperAdmins, $chrootScope)
            ->addSelect('c')
            ->leftJoin('u.chroot', 'c');
        if (isset($filters['search'])) {
            $this->whereContains($qb, $filters['search']);
        }
        if (isset($filters['enabled'])) {
            $qb->andWhere('u.enabled = :enabled')->setParameter('enabled', $filters['enabled']);
        }
        if (isset($filters['group'])) {
            $qb->andWhere(':group MEMBER OF u.groups')->setParameter('group', $filters['group']);
        }

        foreach ([] !== $order ? $order : ['username' => 'ASC'] as $field => $direction) {
            $qb->addOrderBy('u.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('u.id', 'ASC');
        }

        return $qb;
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<User> the users of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }

    /**
     * @param list<int>|null $chrootScope
     */
    private function createViewableQueryBuilder(bool $withSuperAdmins, ?array $chrootScope): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u');
        if (!$withSuperAdmins) {
            // Roles are JSON lists: the quoted name matches the role only, on MariaDB and MySQL alike.
            $superAdminGroups = $this->getEntityManager()->createQueryBuilder()
                ->select('su.id')
                ->from(User::class, 'su')
                ->innerJoin('su.groups', 'sg')
                ->andWhere('sg.roles LIKE :superAdmin');
            $qb->andWhere($qb->expr()->orX('u.userRoles IS NULL', 'u.userRoles NOT LIKE :superAdmin'))
                ->andWhere($qb->expr()->notIn('u.id', $superAdminGroups->getDQL()))
                ->setParameter('superAdmin', '%"ROLE_SUPERADMIN"%');
        }
        if (null !== $chrootScope) {
            $qb->andWhere('IDENTITY(u.chroot) IN (:chrootScope)')->setParameter('chrootScope', $chrootScope);
        }

        return $qb;
    }

    private function whereContains(QueryBuilder $qb, string $search): void
    {
        $like = $qb->expr()->orX();
        foreach (['username', 'email', 'publicName', 'firstName', 'lastName'] as $field) {
            $like->add('LOWER(u.'.$field.') LIKE :search');
        }
        $qb->andWhere($like)
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%');
    }
}
