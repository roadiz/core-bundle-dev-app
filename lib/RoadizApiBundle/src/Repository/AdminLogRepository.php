<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;

/**
 * Log queries of the administration API.
 *
 * @extends ServiceEntityRepository<Log>
 *
 * @internal
 */
final class AdminLogRepository extends ServiceEntityRepository
{
    public function __construct(
        private readonly ManagerRegistry $managers,
        private readonly AdminDocumentRepository $documentRepository,
    ) {
        parent::__construct($managers, Log::class);
    }

    /**
     * Global history, newest first with the id as tiebreaker, without the entries about an entity
     * the actor may not read:
     * - nodes and node-sources (any node-source class): only those of `$readableNodeIds` when
     *   given (a chroot), so also none of a deleted node, as LogVoter;
     * - documents and their translations: none of the documents AdminDocumentRepository leaves out
     *   (raw copies, custom form attachments unless `$withAttachments`).
     * Every other entry only needs ROLE_ACCESS_LOGS, as LogVoter.
     *
     * @param list<int>|null $readableNodeIds null for every node
     * @param array{
     *     after?: \DateTimeInterface,
     *     before?: \DateTimeInterface,
     *     users?: non-empty-list<string>,
     *     entityClasses?: non-empty-list<string>,
     *     levels?: non-empty-list<int>,
     *     channels?: non-empty-list<string>,
     * } $filters
     */
    public function createAdminListQueryBuilder(?array $readableNodeIds, bool $withAttachments, array $filters): QueryBuilder
    {
        // Logs have their own entity manager, which does not map the entities of the subqueries:
        // the default manager maps logs too.
        $em = $this->managers->getManagerForClass(Document::class);
        \assert($em instanceof EntityManagerInterface);
        $qb = $em->createQueryBuilder()->select('l')->from(Log::class, 'l');

        // Fail closed: an entry written with a generated proxy class (by a process still running the previous code
        // after the migration stripping that prefix) escapes the class-based filters below, so it is hidden.
        // ponytail: drop in 2.9, once no 2.7-era process can still write proxy class names.
        $qb->andWhere('l.entityClass IS NULL OR l.entityClass NOT LIKE :proxyClass')->setParameter('proxyClass', 'Proxies%');
        $qb->andWhere('l.entityClass IS NULL OR l.entityClass <> :documentClass OR l.entityId NOT IN ('.$this->documentRepository->hiddenIdsDql($withAttachments).')')
            ->setParameter('documentClass', Document::class);
        $qb->andWhere('l.entityClass IS NULL OR l.entityClass <> :documentTranslationClass OR l.entityId NOT IN ('.$this->documentRepository->hiddenTranslationIdsDql($withAttachments).')')
            ->setParameter('documentTranslationClass', DocumentTranslation::class);
        if (!$withAttachments) {
            // A deleted document may have been a custom form attachment: its entries stay hidden.
            $qb->andWhere('l.entityClass IS NULL OR l.entityClass <> :documentClass OR l.entityId IN (SELECT CONCAT(ed.id, \'\') FROM '.Document::class.' ed)')
                ->andWhere('l.entityClass IS NULL OR l.entityClass <> :documentTranslationClass OR l.entityId IN (SELECT CONCAT(et.id, \'\') FROM '.DocumentTranslation::class.' et)');
        }

        if (null !== $readableNodeIds) {
            $sourceClasses = [NodesSources::class, ...$em->getClassMetadata(NodesSources::class)->subClasses];
            $nodeClasses = [Node::class, ...$sourceClasses];
            $qb->andWhere(
                'l.entityClass IS NULL OR l.entityClass NOT IN (:nodeClasses)'
                .' OR (l.entityClass = :node AND l.entityId IN (:readableNodes))'
                .' OR (l.entityClass IN (:sources) AND l.entityId IN (SELECT CONCAT(rns.id, \'\') FROM '.NodesSources::class.' rns WHERE IDENTITY(rns.node) IN (:readableNodeIds)))'
            )
                ->setParameter('nodeClasses', $nodeClasses, ArrayParameterType::STRING)
                ->setParameter('node', Node::class)
                ->setParameter('sources', $sourceClasses, ArrayParameterType::STRING)
                // An empty IN () would be invalid SQL; 0 is no id.
                ->setParameter('readableNodes', array_map(strval(...), [0, ...$readableNodeIds]), ArrayParameterType::STRING)
                ->setParameter('readableNodeIds', [0, ...$readableNodeIds], ArrayParameterType::INTEGER);
        }

        if (isset($filters['after'])) {
            $qb->andWhere('l.datetime >= :after')->setParameter('after', $filters['after']);
        }
        if (isset($filters['before'])) {
            $qb->andWhere('l.datetime <= :before')->setParameter('before', $filters['before']);
        }
        if (isset($filters['users'])) {
            $qb->andWhere('l.userId IN (:users)')->setParameter('users', $filters['users'], ArrayParameterType::STRING);
        }
        if (isset($filters['entityClasses'])) {
            $qb->andWhere('l.entityClass IN (:entityClasses)')->setParameter('entityClasses', $filters['entityClasses'], ArrayParameterType::STRING);
        }
        if (isset($filters['levels'])) {
            $qb->andWhere('l.level IN (:levels)')->setParameter('levels', $filters['levels'], ArrayParameterType::INTEGER);
        }
        if (isset($filters['channels'])) {
            $qb->andWhere('l.channel IN (:channels)')->setParameter('channels', $filters['channels'], ArrayParameterType::STRING);
        }

        return $qb->addOrderBy('l.datetime', 'DESC')->addOrderBy('l.id', 'DESC');
    }

    /**
     * Entries of a createAdminListQueryBuilder() query counted by entity, author and day (server time zone).
     *
     * @param int $limit maximum number of rows
     *
     * @return list<array{entityClass: string|null, entityId: string|null, userId: string|null, username: string|null, day: string, entries: int, firstAt: string, lastAt: string, lastId: int}>
     */
    public function countByEntityAuthorAndDay(QueryBuilder $queryBuilder, int $limit): array
    {
        /** @var list<array{entityClass: string|null, entityId: string|null, userId: string|null, username: string|null, day: string, entries: int|string, firstAt: string, lastAt: string, lastId: int|string}> $rows */
        $rows = (clone $queryBuilder)
            ->select('l.entityClass', 'l.entityId', 'l.userId', 'l.username', 'SUBSTRING(l.datetime, 1, 10) AS day')
            ->addSelect('COUNT(l.id) AS entries', 'MIN(l.datetime) AS firstAt', 'MAX(l.datetime) AS lastAt', 'MAX(l.id) AS lastId')
            ->groupBy('l.entityClass', 'l.entityId', 'l.userId', 'l.username', 'day')
            ->resetDQLPart('orderBy')
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_map(fn (array $row) => ['entries' => (int) $row['entries'], 'lastId' => (int) $row['lastId']] + $row, $rows);
    }

    /**
     * Logs of these entities, newest first with the id as tiebreaker for a stable pagination.
     * Ids are compared as strings (`entity_id` column) to use the `entity_class, entity_id, datetime`
     * index.
     *
     * @param array<string, list<string>> $entities ids by entity class
     */
    public function createEntityLogsQueryBuilder(array $entities): QueryBuilder
    {
        $qb = $this->createQueryBuilder('l');
        $criteria = $qb->expr()->orX();
        foreach (array_filter($entities) as $class => $ids) {
            $i = $criteria->count();
            $criteria->add(\sprintf('l.entityClass = :class%1$d AND l.entityId IN (:ids%1$d)', $i));
            $qb->setParameter('class'.$i, $class)
                ->setParameter('ids'.$i, $ids, ArrayParameterType::STRING);
        }

        // No entity, no log (an empty IN () would be invalid SQL).
        return $qb->andWhere(0 < $criteria->count() ? $criteria : '1 = 0')
            ->addOrderBy('l.datetime', 'DESC')
            ->addOrderBy('l.id', 'DESC');
    }
}
