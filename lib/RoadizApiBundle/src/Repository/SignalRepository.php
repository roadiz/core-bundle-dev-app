<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<Signal>
 *
 * @internal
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

    /**
     * Recipients of the signal: targeted users, members of the targeted groups and subscribers, minus muted users.
     * Not filtered by account state nor rights.
     *
     * @return array<int, User> by id
     */
    public function findRecipients(Signal $signal): array
    {
        /** @var list<User> $users */
        $users = $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->andWhere(\sprintf(
                'u.id IN (%s) OR u.id IN (%s) OR u.id IN (%s)',
                'SELECT tu.id FROM '.Signal::class.' ts JOIN ts.users tu WHERE ts = :signal',
                'SELECT su.id FROM '.Signal::class.' ss JOIN ss.subscribers su WHERE ss = :signal',
                'SELECT gu.id FROM '.Signal::class.' gs JOIN gs.groups g JOIN g.users gu WHERE gs = :signal',
            ))
            ->andWhere('u.id NOT IN (SELECT mu.id FROM '.Signal::class.' ms JOIN ms.mutedUsers mu WHERE ms = :signal)')
            ->setParameter('signal', $signal)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        $recipients = [];
        foreach ($users as $user) {
            $recipients[(int) $user->getId()] = $user;
        }

        return $recipients;
    }

    /**
     * Ids of the signals among $signalIds that $user receives (targeted, member of a targeted group or subscribed,
     * and not muted).
     *
     * @param list<int> $signalIds
     *
     * @return list<int>
     */
    public function findIdsReceivedBy(User $user, array $signalIds): array
    {
        if ([] === $signalIds) {
            return [];
        }

        return array_values(array_map(intval(...), $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.id IN (:ids)')
            ->andWhere(':user MEMBER OF s.users OR :user MEMBER OF s.subscribers OR EXISTS (SELECT g.id FROM '.Signal::class.' gs JOIN gs.groups g WHERE gs = s AND :user MEMBER OF g.users)')
            ->andWhere(':user NOT MEMBER OF s.mutedUsers')
            ->setParameter('ids', $signalIds)
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleColumnResult()));
    }

    public function isReceivedBy(Signal $signal, User $user): bool
    {
        return null !== $signal->getId() && [] !== $this->findIdsReceivedBy($user, [$signal->getId()]);
    }

    /**
     * Ids of the signals among $signalIds that $user muted.
     *
     * @param list<int> $signalIds
     *
     * @return list<int>
     */
    public function findIdsMutedBy(User $user, array $signalIds): array
    {
        if ([] === $signalIds) {
            return [];
        }

        return array_values(array_map(intval(...), $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.id IN (:ids)')
            ->andWhere(':user MEMBER OF s.mutedUsers')
            ->setParameter('ids', $signalIds)
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleColumnResult()));
    }

    /**
     * Signals of the views, by view id.
     *
     * @param list<View> $views
     *
     * @return array<int, Signal>
     */
    public function findByViews(array $views): array
    {
        if ([] === $views) {
            return [];
        }
        /** @var list<Signal> $signals */
        $signals = $this->findBy(['view' => $views]);
        $byView = [];
        foreach ($signals as $signal) {
            $byView[(int) $signal->getView()->getId()] = $signal;
        }

        return $byView;
    }

    /**
     * Number of signals of the views $owner owns.
     */
    public function countByViewOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->innerJoin('s.view', 'v')
            ->andWhere('v.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
