<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepositoryInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;
use Gedmo\Loggable\Entity\Repository\LogEntryRepository;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;

/**
 * @method UserLogEntry|null findOneByName(string $name)
 * @method UserLogEntry|null find($id, $lockMode = null, $lockVersion = null)
 * @method UserLogEntry|null findOneBy(array $criteria, array $orderBy = null)
 * @method UserLogEntry[]    findAll()
 * @method UserLogEntry[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
final class UserLogEntryRepository extends LogEntryRepository implements ServiceEntityRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        $entityClass = UserLogEntry::class;
        $manager = $registry->getManagerForClass($entityClass);

        if (!$manager instanceof \Doctrine\ORM\EntityManagerInterface) {
            throw new \LogicException(sprintf('Could not find the entity manager for class "%s". Check your Doctrine configuration to make sure it is configured to load this entity’s metadata.', $entityClass));
        }

        // @phpstan-ignore argument.type (UserLogEntry implements LogEntryInterface, not AbstractLogEntry)
        parent::__construct($manager, $manager->getClassMetadata($entityClass));
    }

    /**
     * Log data is stored as JSON: versioned dates come back as {date, timezone_type, timezone} arrays.
     */
    #[\Override]
    protected function mapValue(ClassMetadata $objectMeta, $field, &$value)
    {
        if (\is_array($value) && isset($value['date'], $value['timezone']) && $objectMeta->hasField($field)) {
            $dateClass = match ($objectMeta->getTypeOfField($field)) {
                'date', 'datetime', 'datetime_utc', 'datetimetz', 'time' => \DateTime::class,
                'date_immutable', 'datetime_immutable', 'datetime_utc_immutable', 'datetimetz_immutable', 'time_immutable' => \DateTimeImmutable::class,
                default => null,
            };
            if (null !== $dateClass) {
                $value = new $dateClass($value['date'], new \DateTimeZone($value['timezone']));
            }
        }

        parent::mapValue($objectMeta, $field, $value);
    }

    /**
     * @return int The number of entries
     *
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function countAllBeforeLoggedIn(\DateTime $dateTime): int
    {
        $qb = $this->createQueryBuilder('l');

        // @phpstan-ignore-next-line
        return $qb
            ->select($qb->expr()->countDistinct('l'))
            ->where($qb->expr()->lt('l.loggedAt', ':loggedAt'))
            ->setParameter('loggedAt', $dateTime)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @return int The number of deleted entries
     */
    public function deleteAllBeforeLoggedIn(\DateTime $dateTime): int
    {
        $qb = $this->createQueryBuilder('l');

        return $qb->delete(UserLogEntry::class, 'l')
            ->where($qb->expr()->lt('l.loggedAt', ':loggedAt'))
            ->setParameter('loggedAt', $dateTime)
            ->getQuery()
            ->execute()
        ;
    }

    public function deleteAllExceptCount(int $count): int
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Count must be greater than 0');
        }

        $deleteCount = 0;
        $qb = $this->createQueryBuilder('l');
        // @phpstan-ignore-next-line
        $objects = $qb->select('MAX(l.version) as maxVersion', 'l.objectId', 'l.objectClass')
            ->groupBy('l.objectId', 'l.objectClass')
            ->getQuery()
            ->getArrayResult()
        ;
        $deleteQuery = $qb->delete(UserLogEntry::class, 'l')
            ->andWhere($qb->expr()->eq('l.objectId', ':objectId'))
            ->andWhere($qb->expr()->eq('l.objectClass', ':objectClass'))
            ->andWhere($qb->expr()->lt('l.version', ':lowestVersion'))
            ->getQuery()
        ;

        foreach ($objects as $object) {
            $lowestVersion = (int) $object['maxVersion'] - $count;
            if ($lowestVersion > 1) {
                $deleteCount += $deleteQuery->execute([
                    'objectId' => $object['objectId'],
                    'objectClass' => $object['objectClass'],
                    'lowestVersion' => $lowestVersion,
                ]);
            }
        }

        return $deleteCount;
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
        $entries = $this->createQueryBuilder('e')
            ->andWhere('e.objectClass = :objectClass')
            ->andWhere('e.objectId = :objectId')
            // Gedmo stores the mapped class name (never a proxy: the concrete NS* class of a
            // node-source) and the id as a string.
            ->setParameter('objectClass', $this->getEntityManager()->getClassMetadata($subject::class)->getName())
            ->setParameter('objectId', $id)
            ->addOrderBy('e.version', 'DESC')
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
     * Turns a date converted from the legacy PHP-serialized data (unserialized without allowed classes)
     * into the `{date, timezone_type, timezone}` form of the JSON data: the `__PHP_Incomplete_Class`
     * object, or its JSON form carrying a `__PHP_Incomplete_Class_Name` key. Other values are returned as is.
     */
    public static function normalizeLegacyDate(mixed $value): mixed
    {
        $array = $value instanceof \__PHP_Incomplete_Class ? (array) $value : $value;
        if (
            !\is_array($array)
            || !\in_array($array['__PHP_Incomplete_Class_Name'] ?? null, [\DateTime::class, \DateTimeImmutable::class], true)
        ) {
            return $value;
        }
        unset($array['__PHP_Incomplete_Class_Name']);
        $keys = array_keys($array);
        sort($keys);

        return ['date', 'timezone', 'timezone_type'] === $keys ? $array : $value;
    }

    /**
     * Entry data is stored as JSON (DBAL 4 `array` type): dates come back as
     * `{date, timezone_type, timezone}` arrays, with a `__PHP_Incomplete_Class_Name` key when converted
     * from 2.7 data before the 2.8 migrations were fixed.
     */
    private static function reviveDate(mixed $value): mixed
    {
        $value = self::normalizeLegacyDate($value);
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
