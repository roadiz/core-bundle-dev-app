<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\MappingException;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<InboxEntry>
 *
 * @internal
 */
final class InboxEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxEntry::class);
    }

    public function findOpen(User $user, string $type, string $sourceClass, string $sourceId): ?InboxEntry
    {
        return $this->findOneBy(['user' => $user, 'type' => $type, 'sourceClass' => $sourceClass, 'sourceId' => $sourceId, 'open' => true]);
    }

    /**
     * Open entries of every user for a source.
     *
     * @return list<InboxEntry>
     */
    public function findOpenBySource(string $type, string $sourceClass, string $sourceId): array
    {
        return array_values($this->findBy(['type' => $type, 'sourceClass' => $sourceClass, 'sourceId' => $sourceId, 'open' => true]));
    }

    /**
     * Counts of the open entries of $user among the sources, by source id (a source without open entry is absent).
     *
     * @param list<string> $sourceIds
     *
     * @return array<string, int|null>
     */
    public function findOpenCountsBySources(User $user, string $type, string $sourceClass, array $sourceIds): array
    {
        if ([] === $sourceIds) {
            return [];
        }
        /** @var list<array{sourceId: string, count: int|null}> $rows */
        $rows = $this->createQueryBuilder('e')
            ->select('e.sourceId', 'e.count')
            ->andWhere('e.user = :user')
            ->andWhere('e.type = :type')
            ->andWhere('e.sourceClass = :sourceClass')
            ->andWhere('e.sourceId IN (:sourceIds)')
            ->andWhere('e.open = true')
            ->setParameter('user', $user)
            ->setParameter('type', $type)
            ->setParameter('sourceClass', $sourceClass)
            ->setParameter('sourceIds', $sourceIds)
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['sourceId']] = null !== $row['count'] ? (int) $row['count'] : null;
        }

        return $counts;
    }

    /**
     * Latest entry of the source resolved since $resolvedSince, which may be opened again.
     */
    public function findReopenable(User $user, string $type, string $sourceClass, string $sourceId, \DateTimeImmutable $resolvedSince): ?InboxEntry
    {
        $entry = $this->createQueryBuilder('e')
            ->andWhere('e.user = :user')
            ->andWhere('e.type = :type')
            ->andWhere('e.sourceClass = :sourceClass')
            ->andWhere('e.sourceId = :sourceId')
            ->andWhere('e.open IS NULL')
            ->andWhere('e.resolvedAt >= :since')
            ->orderBy('e.resolvedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setParameter('user', $user)
            ->setParameter('type', $type)
            ->setParameter('sourceClass', $sourceClass)
            ->setParameter('sourceId', $sourceId)
            ->setParameter('since', $resolvedSince, Types::DATETIME_IMMUTABLE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $entry instanceof InboxEntry ? $entry : null;
    }

    /**
     * Entry of $user only: another user's entry is never returned.
     */
    public function findOneOwnedBy(int $id, User $user): ?InboxEntry
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }

    /**
     * Entries of $user of the declared sources, newest first. Archived entries are only listed with
     * $archived = true.
     *
     * @param array<string, class-string>        $declaredSources source class by entry type, see InboxManager::getDeclaredSources()
     * @param non-empty-list<string>|null        $types
     * @param non-empty-list<InboxPriority>|null $priorities
     */
    public function createByUserQueryBuilder(
        User $user,
        array $declaredSources,
        bool $archived = false,
        ?bool $unread = null,
        ?bool $resolved = null,
        ?array $types = null,
        ?array $priorities = null,
        ?string $sourceId = null,
    ): QueryBuilder {
        $queryBuilder = $this->createQueryBuilder('e')
            ->andWhere('e.user = :user')
            ->andWhere($archived ? 'e.archivedAt IS NOT NULL' : 'e.archivedAt IS NULL')
            ->orderBy('e.raisedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setParameter('user', $user);
        $this->andWhereDeclared($queryBuilder, $declaredSources);
        if (null !== $unread) {
            $queryBuilder->andWhere($unread ? 'e.readAt IS NULL' : 'e.readAt IS NOT NULL');
        }
        if (null !== $resolved) {
            $queryBuilder->andWhere($resolved ? 'e.open IS NULL' : 'e.open = true');
        }
        if (null !== $types) {
            $queryBuilder->andWhere('e.type IN (:types)')->setParameter('types', $types);
        }
        if (null !== $priorities) {
            $queryBuilder->andWhere('e.priority IN (:priorities)')
                ->setParameter('priorities', array_map(fn (InboxPriority $priority) => $priority->value, $priorities));
        }
        if (null !== $sourceId) {
            $queryBuilder->andWhere('e.sourceId = :sourceId')->setParameter('sourceId', $sourceId);
        }

        return $queryBuilder;
    }

    /**
     * Unread entries of $user of the declared sources, archived ones excluded. Entries their producer
     * hides from the reader (describe() returning null) are still counted.
     *
     * @param array<string, class-string> $declaredSources source class by entry type, see InboxManager::getDeclaredSources()
     */
    public function countUnread(User $user, array $declaredSources): int
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.user = :user')
            ->andWhere('e.archivedAt IS NULL')
            ->andWhere('e.readAt IS NULL')
            ->setParameter('user', $user);
        $this->andWhereDeclared($queryBuilder, $declaredSources);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * @param array<string, class-string> $declaredSources
     */
    private function andWhereDeclared(QueryBuilder $queryBuilder, array $declaredSources): void
    {
        if ([] === $declaredSources) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }
        $conditions = [];
        $index = 0;
        foreach ($declaredSources as $type => $sourceClass) {
            $conditions[] = \sprintf('(e.type = :declaredType%1$d AND e.sourceClass = :declaredClass%1$d)', $index);
            $queryBuilder->setParameter('declaredType'.$index, $type)->setParameter('declaredClass'.$index, $sourceClass);
            ++$index;
        }
        $queryBuilder->andWhere($queryBuilder->expr()->orX(...$conditions));
    }

    /**
     * Bulk update: managed InboxEntry instances are not refreshed.
     *
     * @return int number of entries marked as read
     */
    public function markAllReadOf(User $user, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('e')
            ->update()
            ->set('e.readAt', ':now')
            ->where('e.user = :user')
            ->andWhere('e.readAt IS NULL')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    /**
     * @return int number of deleted entries, of every user
     */
    public function deleteBySource(string $type, string $sourceClass, string $sourceId): int
    {
        return (int) $this->createQueryBuilder('e')
            ->delete()
            ->where('e.type = :type')
            ->andWhere('e.sourceClass = :sourceClass')
            ->andWhere('e.sourceId = :sourceId')
            ->setParameter('type', $type)
            ->setParameter('sourceClass', $sourceClass)
            ->setParameter('sourceId', $sourceId)
            ->getQuery()
            ->execute();
    }

    /**
     * Deletes entries resolved before $before. Archived entries follow the same rule: an archived entry still open, or
     * resolved recently, may still be raised or reopened.
     *
     * @return int number of deleted entries
     */
    public function purgeBefore(\DateTimeImmutable $before): int
    {
        return (int) $this->createQueryBuilder('e')
            ->delete()
            ->where('e.resolvedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<string>
     */
    public function findSourceClasses(): array
    {
        return array_values(array_map(\strval(...), $this->createQueryBuilder('e')
            ->select('DISTINCT e.sourceClass')
            ->getQuery()
            ->getSingleColumnResult()));
    }

    /**
     * Deletes the entries of $sourceClass whose source no longer exists, or all of them when the
     * class is no longer a Doctrine entity with a single identifier (a renamed class is updated by
     * the migration that renames it). Entries of a class whose identifier is not an integer are kept:
     * InboxManager never writes them, and a text source_id cannot be compared to a binary UUID.
     *
     * @return int number of deleted entries
     */
    public function deleteOrphans(string $sourceClass): int
    {
        $entityManager = $this->getEntityManager();
        $connection = $entityManager->getConnection();
        $table = $this->getClassMetadata()->getTableName();

        try {
            $metadata = class_exists($sourceClass) ? $entityManager->getClassMetadata($sourceClass) : null;
        } catch (MappingException|\Doctrine\ORM\Mapping\MappingException) {
            $metadata = null;
        }
        if (null === $metadata || $metadata->isIdentifierComposite || $metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
            return (int) $connection->delete($table, ['source_class' => $sourceClass]);
        }
        $identifierType = $metadata->getTypeOfField($metadata->getSingleIdentifierFieldName());
        if (!\in_array($identifierType, [Types::INTEGER, Types::SMALLINT, Types::BIGINT], true)) {
            return 0;
        }

        $platform = $connection->getDatabasePlatform();
        // Identifiers come from Doctrine metadata, never from the stored class name.
        $sourceTable = $platform->quoteSingleIdentifier($metadata->getTableName());
        $sourceIdColumn = $platform->quoteSingleIdentifier($metadata->getSingleIdentifierColumnName());

        return (int) $connection->executeStatement(
            \sprintf(
                'DELETE FROM %1$s WHERE source_class = ? AND NOT EXISTS (SELECT 1 FROM %2$s s WHERE s.%3$s = %1$s.source_id)',
                $table,
                $sourceTable,
                $sourceIdColumn,
            ),
            [$sourceClass],
        );
    }
}
