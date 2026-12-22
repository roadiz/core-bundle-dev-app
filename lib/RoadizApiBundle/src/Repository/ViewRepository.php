<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<View>
 *
 * @internal
 */
final class ViewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, View::class);
    }

    /**
     * Views owned by $user and shared views, sorted by name then id. Shared views are not filtered by listing rights:
     * callers vote ViewVoter::READ on each.
     *
     * @return list<View>
     */
    public function findOwnedOrShared(User $user, ?string $resourceClass = null, ?string $operation = null, ?bool $shared = null): array
    {
        $qb = $this->createQueryBuilder('v')
            ->andWhere('v.owner = :user OR v.shared = true')
            ->setParameter('user', $user)
            ->addOrderBy('v.name', 'ASC')
            ->addOrderBy('v.id', 'ASC');
        if (null !== $resourceClass) {
            $qb->andWhere('v.resourceClass = :resourceClass')->setParameter('resourceClass', $resourceClass);
        }
        if (null !== $operation) {
            $qb->andWhere('v.operation = :operation')->setParameter('operation', $operation);
        }
        if (null !== $shared) {
            $qb->andWhere('v.shared = :shared')->setParameter('shared', $shared);
        }

        /* @var list<View> */
        return $qb->getQuery()->getResult();
    }

    public function countByOwner(User $owner): int
    {
        return $this->count(['owner' => $owner]);
    }

    /**
     * Deletes the personal views whose owner was deleted (no voter grants them anymore).
     *
     * @return int number of deleted views
     */
    public function deleteOwnerlessPersonal(): int
    {
        return (int) $this->createQueryBuilder('v')
            ->delete()
            ->where('v.owner IS NULL')
            ->andWhere('v.shared = false')
            ->getQuery()
            ->execute();
    }
}
