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

    /**
     * A version of an entity and the values of its versioned properties at that version, by
     * property name: Gedmo only records changed values, so they are replayed from the latest entry
     * down as LogEntryRepository::revert() does, without touching the entity (a flush would save
     * it). Null when the version does not exist.
     *
     * ponytail: loads every entry up to the version; versions purges (`versions:purge`) bound
     * them, stop at the first entry holding every versioned property if that is not enough.
     *
     * @return array{UserLogEntry, array<string, mixed>}|null
     */
    public function findVersionState(object $subject, string $id, int $version): ?array
    {
        /** @var list<UserLogEntry> $entries */
        $entries = $this->createVersionsQueryBuilder($subject, $id)
            ->andWhere('e.version <= :version')
            ->setParameter('version', $version)
            ->getQuery()
            ->getResult();
        if ($version !== ($entries[0] ?? null)?->getVersion()) {
            return null;
        }

        $state = [];
        foreach ($entries as $entry) {
            // The most recent value of each property wins, null values included.
            $state += array_map(self::reviveDate(...), $entry->getData() ?? []);
        }

        return [$entries[0], $state];
    }

    /**
     * Entry data is stored as JSON (DBAL 4 `array` type): dates come back as
     * `{date, timezone_type, timezone}` arrays. Legacy PHP-serialized entries keep their objects.
     */
    private static function reviveDate(mixed $value): mixed
    {
        if (!\is_array($value) || 3 !== \count($value) || !\array_key_exists('timezone_type', $value)
            || !\is_string($value['date'] ?? null) || !\is_string($value['timezone'] ?? null)) {
            return $value;
        }
        try {
            return new \DateTime($value['date'], new \DateTimeZone($value['timezone']));
        } catch (\Exception) {
            return $value;
        }
    }
}
