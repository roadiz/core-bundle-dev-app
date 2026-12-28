<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @method User|null findOneByName(string $name)
 * @method User|null find($id, $lockMode = null, $lockVersion = null)
 * @method User|null findOneBy(array $criteria, array $orderBy = null)
 * @method User[]    findAll()
 * @method User[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends EntityRepository<User>
 */
final class UserRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, User::class, $dispatcher);
    }

    /**
     * @param string $username
     *
     * @throws \Doctrine\ORM\NoResultException
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function usernameExists($username): bool
    {
        $qb = $this->createQueryBuilder('u');
        $qb->select($qb->expr()->count('u.username'))
            ->andWhere($qb->expr()->eq('u.username', ':username'))
            ->setParameter('username', $username)
            ->setCacheable(true);

        return (bool) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @throws \Doctrine\ORM\NoResultException
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function emailExists(string $email): bool
    {
        $qb = $this->createQueryBuilder('u');
        $qb->select($qb->expr()->count('u.email'))
            ->andWhere($qb->expr()->eq('u.email', ':email'))
            ->setParameter('email', $email)
            ->setCacheable(true);

        return (bool) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Find all users that did not logged-in since a number of days, including users that never logged-in using
     * their creation date.
     *
     * @return User[]
     *
     * @throws \Exception
     */
    public function findAllInactiveSinceDays(int $days): array
    {
        $qb = $this->createQueryBuilder('u');
        $qb->andWhere($qb->expr()->orX(
            // If user never logged in, we compare with creation date
            $qb->expr()->andX(
                $qb->expr()->isNull('u.lastLogin'),
                $qb->expr()->lt('u.createdAt', ':lastLogin')
            ),
            $qb->expr()->lt('u.lastLogin', ':lastLogin'),
        ))->setParameter('lastLogin', new \DateTimeImmutable('-'.$days.' days'));

        return $qb->getQuery()->getResult();
    }

    /**
     * Pairs of distinct users where the email of one is the username of the other, case-insensitively: both match
     * the same login identifier (see findOneByUserIdentifier()).
     *
     * @return list<array{emailUserId: int, emailUsername: string, email: string, usernameUserId: int, username: string}>
     */
    public function findUsernameEmailCollisions(): array
    {
        /** @var list<array{emailUserId: int, emailUsername: string, email: string, usernameUserId: int, username: string}> $collisions */
        $collisions = $this->getEntityManager()->createQuery(sprintf(
            'SELECT a.id AS emailUserId, a.username AS emailUsername, a.email AS email,
                    b.id AS usernameUserId, b.username AS username
             FROM %1$s a, %1$s b
             WHERE LOWER(a.email) = LOWER(b.username) AND a.id <> b.id
             ORDER BY a.id ASC, b.id ASC',
            User::class,
        ))->getArrayResult();

        return $collisions;
    }

    public function findOneByUserIdentifier(string $userIdentifier): ?User
    {
        if (empty($userIdentifier)) {
            return null;
        }

        $qb = $this->createQueryBuilder('u');
        $qb
            ->andWhere($qb->expr()->orX(
                $qb->expr()->eq('u.username', ':username'),
                $qb->expr()->eq('u.email', ':username'),
            ))
            ->setMaxResults(1)
            ->setParameter('username', $userIdentifier);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Superadmin accounts able to log in (enabled, not locked, not expired), holding ROLE_SUPERADMIN directly or
     * through a group. Never cached: it must see the changes flushed in the current transaction.
     *
     * @param list<int|string|null> $excludedIds   users not counted
     * @param Group|null            $excludedGroup group whose roles are not counted
     */
    public function countActiveSuperAdmins(array $excludedIds = [], ?Group $excludedGroup = null): int
    {
        $qb = $this->createQueryBuilder('u');
        $qb->select($qb->expr()->countDistinct('u.id'))
            ->leftJoin('u.groups', 'g')
            ->andWhere($qb->expr()->eq('u.enabled', ':enabled'))
            ->andWhere($qb->expr()->eq('u.locked', ':locked'))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('u.expiresAt'),
                $qb->expr()->gt('u.expiresAt', ':now'),
            ))
            // Roles are JSON lists: the quoted name matches the role only, on MariaDB and MySQL alike.
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like('u.userRoles', ':role'),
                null !== $excludedGroup
                    ? $qb->expr()->andX($qb->expr()->like('g.roles', ':role'), $qb->expr()->neq('g.id', ':excludedGroup'))
                    : $qb->expr()->like('g.roles', ':role'),
            ))
            ->setParameter('enabled', true)
            ->setParameter('locked', false)
            ->setParameter('now', new \DateTime())
            ->setParameter('role', '%"ROLE_SUPERADMIN"%');
        if (null !== $excludedGroup) {
            $qb->setParameter('excludedGroup', $excludedGroup->getId());
        }
        $excludedIds = array_values(array_filter($excludedIds, fn ($id) => null !== $id));
        if ([] !== $excludedIds) {
            $qb->andWhere($qb->expr()->notIn('u.id', ':excluded'))
                ->setParameter('excluded', $excludedIds);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Users restricted to a node subtree, with their chroot node.
     *
     * @return list<User>
     */
    public function findChrooted(): array
    {
        return $this->createQueryBuilder('u')
            ->addSelect('c')
            ->innerJoin('u.chroot', 'c')
            ->getQuery()
            ->getResult();
    }
}
