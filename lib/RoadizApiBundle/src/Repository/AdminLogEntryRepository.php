<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;

/**
 * Version (Gedmo loggable entry) queries of the administration API.
 *
 * @extends ServiceEntityRepository<UserLogEntry>
 *
 * @internal
 */
final class AdminLogEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserLogEntry::class);
    }

    /**
     * Versions of an entity, newest first (version numbers are unique per entity).
     *
     * @param string $id entity id, as Gedmo stores it
     */
    public function createVersionsQueryBuilder(object $subject, string $id): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.objectClass = :objectClass')
            ->andWhere('e.objectId = :objectId')
            // Gedmo stores the mapped class name (never a proxy: the concrete NS* class of a
            // node-source) and the id as a string.
            ->setParameter('objectClass', $this->getEntityManager()->getClassMetadata($subject::class)->getName())
            ->setParameter('objectId', $id)
            ->addOrderBy('e.version', 'DESC');
    }

    /**
     * Dates of the latest version of entities of mapped classes, as findLatestVersionDate().
     *
     * @param array<string, list<string>> $ids entity ids (as Gedmo stores them) by mapped class name
     *
     * @return array<string, array<string, \DateTimeInterface>> by class name then id, entities without version omitted
     */
    public function findLatestVersionDates(array $ids): array
    {
        $dates = [];
        foreach ($ids as $class => $classIds) {
            if ([] === $classIds) {
                continue;
            }
            /** @var list<array{objectId: string, loggedAt: \DateTimeInterface|null}> $rows */
            $rows = $this->createQueryBuilder('e')
                ->select('e.objectId AS objectId', 'e.loggedAt AS loggedAt')
                ->andWhere('e.objectClass = :objectClass')
                ->andWhere('e.objectId IN (:objectIds)')
                ->andWhere('e.version = (SELECT MAX(l.version) FROM '.UserLogEntry::class.' l WHERE l.objectClass = e.objectClass AND l.objectId = e.objectId)')
                ->setParameter('objectClass', $class)
                ->setParameter('objectIds', $classIds)
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                if (null !== $row['loggedAt']) {
                    $dates[$class][(string) $row['objectId']] = $row['loggedAt'];
                }
            }
        }

        return $dates;
    }

    /**
     * Date of the latest version of an entity, null without version.
     *
     * @param string $id entity id, as Gedmo stores it
     */
    public function findLatestVersionDate(object $subject, string $id): ?\DateTimeInterface
    {
        /** @var UserLogEntry|null $entry */
        $entry = $this->createVersionsQueryBuilder($subject, $id)->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $entry?->getLoggedAt();
    }
}
