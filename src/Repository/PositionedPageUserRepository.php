<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PositionedPageUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PositionedPageUser>
 */
final class PositionedPageUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PositionedPageUser::class);
    }

    /**
     * Page users, with their user and page fetched, sorted by id.
     */
    public function createAdminListQueryBuilder(?int $userId): QueryBuilder
    {
        $qb = $this->createQueryBuilder('ppu')
            ->addSelect('u', 'ns')
            ->leftJoin('ppu.user', 'u')
            ->leftJoin('ppu.nodeSource', 'ns')
            ->addOrderBy('ppu.id', 'ASC');
        if (null !== $userId) {
            $qb->andWhere('u.id = :user')->setParameter('user', $userId);
        }

        return $qb;
    }
}
