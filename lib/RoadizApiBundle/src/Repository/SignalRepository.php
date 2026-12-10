<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;

/**
 * @extends ServiceEntityRepository<Signal>
 */
final class SignalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Signal::class);
    }

    public function findOneByView(View $view): ?Signal
    {
        return $this->findOneBy(['view' => $view]);
    }

    /**
     * Signals whose next scheduled evaluation is due, oldest first.
     *
     * @return list<Signal>
     */
    public function findDue(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<Signal> $signals */
        $signals = $this->createQueryBuilder('s')
            ->andWhere('s.nextRunAt <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy('s.nextRunAt', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $signals;
    }
}
