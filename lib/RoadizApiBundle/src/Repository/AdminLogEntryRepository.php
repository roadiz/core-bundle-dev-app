<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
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
     * Versions of a node-source, newest first (version numbers are unique per node-source).
     */
    public function createVersionsQueryBuilder(NodesSources $source): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.objectClass = :objectClass')
            ->andWhere('e.objectId = :objectId')
            // Gedmo stores the generated class name (never a proxy) and the id as a string.
            ->setParameter('objectClass', $this->getEntityManager()->getClassMetadata($source::class)->getName())
            ->setParameter('objectId', (string) $source->getId())
            ->addOrderBy('e.version', 'DESC');
    }

    /**
     * A version of a node-source and the values of its versioned properties at that version, by
     * property name: Gedmo only records changed values, so they are replayed from the latest entry
     * down as LogEntryRepository::revert() does, without touching the entity (a flush would save
     * it). Null when the version does not exist.
     *
     * ponytail: loads every entry up to the version; versions purges (`versions:purge`) bound
     * them, stop at the first entry holding every versioned property if that is not enough.
     *
     * @return array{UserLogEntry, array<string, mixed>}|null
     */
    public function findVersionState(NodesSources $source, int $version): ?array
    {
        /** @var list<UserLogEntry> $entries */
        $entries = $this->createVersionsQueryBuilder($source)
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
            $state += $entry->getData() ?? [];
        }

        return [$entries[0], $state];
    }
}
