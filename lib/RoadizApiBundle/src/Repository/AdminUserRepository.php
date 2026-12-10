<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
        $qb = $this->createQueryBuilder('u');
        $like = $qb->expr()->orX();
        foreach (['username', 'email', 'publicName', 'firstName', 'lastName'] as $field) {
            $like->add('LOWER(u.'.$field.') LIKE :search');
        }
        $qb->andWhere($like)
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')
            ->addOrderBy('u.updatedAt', 'DESC')
            ->addOrderBy('u.id', 'ASC');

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

        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }
}
