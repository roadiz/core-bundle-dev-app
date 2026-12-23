<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;

/**
 * Document queries of the administration API: private documents included, raw copies (the
 * original of a downscaled image) excluded, as in the back-office lists. No query event is
 * dispatched (the public API filters private documents through them).
 *
 * @extends ServiceEntityRepository<Document>
 *
 * @internal
 */
final class AdminDocumentRepository extends ServiceEntityRepository
{
    /** Sortable document fields. */
    public const array ORDER_FIELDS = ['id', 'filename', 'filesize', 'createdAt', 'updatedAt'];

    public function __construct(
        ManagerRegistry $registry,
        private readonly DocumentRepository $documentRepository,
    ) {
        parent::__construct($registry, Document::class);
    }

    /**
     * Documents with these ids that are not raw copies, sorted by id.
     *
     * @param list<int|string> $ids
     *
     * @return list<Document>
     */
    public function findByIds(array $ids): array
    {
        return $this->findBy(['id' => $ids, 'raw' => false], ['id' => 'ASC']);
    }

    /**
     * A document that is not a raw copy.
     */
    public function findOneById(int $id): ?Document
    {
        return $this->findOneBy(['id' => $id, 'raw' => false]);
    }

    /**
     * Sorted document list, with a unique tiebreaker (id) for a stable pagination.
     *
     * Mirrors DocumentVoter::READ and READ_PRIVATE of Core, which only need ROLE_ACCESS_DOCUMENTS
     * (required by the operation), except for attachments of custom form answers, which also need
     * CustomFormAnswerVoter::READ: they are left out unless `$withAttachments` (see
     * notAttachmentCondition()).
     *
     * @param array{
     *     search?: string,
     *     private?: bool,
     *     mimeType?: string,
     *     embedPlatform?: string,
     *     folders?: non-empty-array<int>,
     *     hasFolder?: bool,
     *     hasAlt?: bool,
     *     hasDescription?: bool,
     *     hasCopyright?: bool,
     *     translation?: int,
     *     orphan?: bool,
     *     duplicate?: bool,
     *     createdAfter?: \DateTimeImmutable,
     *     createdBefore?: \DateTimeImmutable,
     * } $filters `hasAlt`, `hasDescription`, `hasCopyright`: with a non-blank translated name,
     *            description or copyright (same TRIM rule as findWithoutMetadata()), in
     *            `translation` when given, else in any translation
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(bool $withAttachments, array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d')
            ->andWhere('d.raw = false');
        if (!$withAttachments) {
            $qb->andWhere($this->notAttachmentCondition('d', 'a1'));
        }

        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(dt.document)')
                ->from(DocumentTranslation::class, 'dt')
                ->andWhere('LOWER(dt.name) LIKE :search OR LOWER(dt.description) LIKE :search OR LOWER(dt.copyright) LIKE :search');
            $qb->andWhere($qb->expr()->orX(
                'LOWER(d.filename) LIKE :search',
                'LOWER(d.embedId) LIKE :search',
                $qb->expr()->in('d.id', $translations->getDQL()),
            ))->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }

        if (isset($filters['mimeType'])) {
            // `image` matches every image type, `image/png` only PNG images.
            $qb->andWhere(str_contains($filters['mimeType'], '/') ? 'd.mimeType = :mimeType' : 'd.mimeType LIKE :mimeType')
                ->setParameter('mimeType', str_contains($filters['mimeType'], '/') ? $filters['mimeType'] : addcslashes($filters['mimeType'], '%_\\').'/%');
        }

        if (isset($filters['folders'])) {
            $inFolders = $this->getEntityManager()->createQueryBuilder()
                ->select('fd.id')
                ->from(Folder::class, 'f')
                ->innerJoin('f.documents', 'fd')
                ->andWhere('f.id IN (:folders)');
            $qb->andWhere($qb->expr()->in('d.id', $inFolders->getDQL()))->setParameter('folders', $filters['folders']);
        }

        if (isset($filters['hasFolder'])) {
            $qb->andWhere($filters['hasFolder'] ? 'd.folders IS NOT EMPTY' : 'd.folders IS EMPTY');
        }

        foreach (['hasAlt' => 'name', 'hasDescription' => 'description', 'hasCopyright' => 'copyright'] as $filter => $field) {
            if (!isset($filters[$filter])) {
                continue;
            }
            $alias = 'm'.$field;
            $values = $this->getEntityManager()->createQueryBuilder()
                ->select($alias.'.id')
                ->from(DocumentTranslation::class, $alias)
                ->andWhere($alias.'.document = d')
                ->andWhere(\sprintf("COALESCE(TRIM(%s.%s), '') <> ''", $alias, $field));
            if (isset($filters['translation'])) {
                $values->andWhere(\sprintf('IDENTITY(%s.translation) = :translation', $alias));
                $qb->setParameter('translation', $filters['translation']);
            }
            $qb->andWhere(($filters[$filter] ? '' : 'NOT ').'EXISTS ('.$values->getDQL().')');
        }

        if (isset($filters['orphan'])) {
            // Same rule as the back-office "unused documents" list and documents:prune:unused.
            $unused = $this->documentRepository->unusedCondition($qb, 'd');
            $qb->andWhere($filters['orphan'] ? $unused : 'NOT ('.$unused.')');
        }

        if (isset($filters['duplicate'])) {
            // Another readable document with the same file hash: unreadable twins are not revealed.
            $twins = $this->getEntityManager()->createQueryBuilder()
                ->select('d2.id')
                ->from(Document::class, 'd2')
                ->andWhere('d2.fileHash = d.fileHash')
                ->andWhere('d2.fileHashAlgorithm = d.fileHashAlgorithm')
                ->andWhere('d2.raw = false')
                ->andWhere('d2.id <> d.id');
            if (!$withAttachments) {
                $twins->andWhere($this->notAttachmentCondition('d2', 'a2'));
            }
            $duplicate = 'EXISTS ('.$twins->getDQL().')';
            $qb->andWhere($filters['duplicate'] ? $duplicate : 'NOT '.$duplicate);
        }

        foreach ([
            'private' => 'd.private = :private',
            'embedPlatform' => 'd.embedPlatform = :embedPlatform',
            'createdAfter' => 'd.createdAt >= :createdAfter',
            'createdBefore' => 'd.createdAt <= :createdBefore',
        ] as $filter => $condition) {
            if (isset($filters[$filter])) {
                $qb->andWhere($condition)->setParameter($filter, $filters[$filter]);
            }
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('d.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('d.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Documents matching `$search` as the `search` filter of createAdminListQueryBuilder(), most
     * recently updated first.
     *
     * @return array{list<Document>, int} a page and the total
     */
    public function search(bool $withAttachments, string $search, int $offset, int $limit): array
    {
        $paginator = new Paginator(
            $this->createAdminListQueryBuilder($withAttachments, ['search' => $search], ['updatedAt' => 'DESC'])
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->getQuery(),
            false,
        );

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Number of documents listed by createAdminListQueryBuilder() filed in the given folders, a
     * document counted once per folder.
     *
     * @param non-empty-list<int> $folderIds
     */
    public function countInFolders(bool $withAttachments, array $folderIds): int
    {
        return (int) $this->createAdminListQueryBuilder($withAttachments, [])
            ->resetDQLPart('orderBy')
            ->select('COUNT(d.id)')
            ->innerJoin('d.folders', 'f')
            ->andWhere('f.id IN (:folderIds)')
            ->setParameter('folderIds', $folderIds)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Number of documents listed by createAdminListQueryBuilder() filed in each folder itself (`direct`), and in the
     * folder or its descendants (`subtree`, as its `folders` filter), each document counted once. One query, whatever
     * the number of folders and their depth.
     *
     * @param list<int> $folderIds
     *
     * @return array<int, array{direct: int, subtree: int}> by folder id, folders without documents omitted
     */
    public function countByFolder(bool $withAttachments, array $folderIds): array
    {
        if ([] === $folderIds) {
            return [];
        }
        // DQL has no recursive query: only the listed documents come from it (a query without parameter).
        $listed = $this->createAdminListQueryBuilder($withAttachments, [])
            ->resetDQLPart('orderBy')
            ->select('d.id')
            ->getQuery()
            ->getSQL();
        \assert(\is_string($listed));

        // UNION (distinct) also ends on a cycle of folders.
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE subtree (root_id, folder_id) AS (
                SELECT id, id FROM folders WHERE id IN (:folders)
                UNION
                SELECT subtree.root_id, child.id FROM subtree INNER JOIN folders child ON child.parent_id = subtree.folder_id
            )
            SELECT subtree.root_id AS folder,
                COUNT(DISTINCT CASE WHEN subtree.folder_id = subtree.root_id THEN filed.document_id END) AS direct_total,
                COUNT(DISTINCT filed.document_id) AS subtree_total
            FROM subtree
            INNER JOIN documents_folders filed ON filed.folder_id = subtree.folder_id
            WHERE filed.document_id IN ('.$listed.')
            GROUP BY subtree.root_id',
            ['folders' => $folderIds],
            ['folders' => ArrayParameterType::INTEGER],
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['folder']] = ['direct' => (int) $row['direct_total'], 'subtree' => (int) $row['subtree_total']];
        }

        return $counts;
    }

    /**
     * Documents listed by createAdminListQueryBuilder() filed in at least one of the given
     * folders, sorted by id, with their translations and folders.
     *
     * @param non-empty-list<int> $folderIds
     *
     * @return list<Document>
     */
    public function findInFolders(bool $withAttachments, array $folderIds): array
    {
        /** @var list<Document> $documents */
        $documents = $this->createAdminListQueryBuilder($withAttachments, ['folders' => $folderIds])
            ->addSelect('dt', 'dtt', 'df')
            ->leftJoin('d.documentTranslations', 'dt')
            ->leftJoin('dt.translation', 'dtt')
            ->leftJoin('d.folders', 'df')
            ->getQuery()
            ->getResult();

        return $documents;
    }

    /**
     * Documents listed by createAdminListQueryBuilder() whose translation has no description or no
     * copyright (missing translation, null or blank value), sorted by id, with these values.
     *
     * @return array{list<array{document: Document, description: string|null, copyright: string|null}>, int} a page and the total
     */
    public function findWithoutMetadata(bool $withAttachments, int $translationId, int $offset, int $limit): array
    {
        $qb = $this->createAdminListQueryBuilder($withAttachments, [])
            ->addSelect('dt.description AS description', 'dt.copyright AS copyright')
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'IDENTITY(dt.translation) = :translation')
            ->andWhere("COALESCE(TRIM(dt.description), '') = '' OR COALESCE(TRIM(dt.copyright), '') = ''")
            ->setParameter('translation', $translationId);

        $total = (int) (clone $qb)->select('COUNT(d.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }
        /** @var list<array{0: Document, description: string|null, copyright: string|null}> $rows */
        $rows = $qb->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        return [array_map(fn (array $row) => [
            'document' => $row[0],
            'description' => $row['description'],
            'copyright' => $row['copyright'],
        ], $rows), $total];
    }

    /**
     * Number of documents of each mime type, filtered as createAdminListQueryBuilder() (raw
     * copies excluded, attachments unless `$withAttachments`). A document without mime type
     * counts as `application/octet-stream`, as Document::getMimeType().
     *
     * @return array<string, int> count by mime type, sorted by mime type
     */
    public function countByMimeType(bool $withAttachments): array
    {
        $rows = $this->createAdminListQueryBuilder($withAttachments, [])
            ->resetDQLPart('orderBy')
            ->select('d.mimeType AS mimeType', 'COUNT(d.id) AS total')
            ->groupBy('d.mimeType')
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $mimeType = \is_string($row['mimeType']) ? $row['mimeType'] : 'application/octet-stream';
            $counts[$mimeType] = ($counts[$mimeType] ?? 0) + (int) $row['total'];
        }
        ksort($counts, \SORT_STRING);

        return $counts;
    }

    /**
     * DQL selecting, as strings, the ids of the documents left out of createAdminListQueryBuilder()
     * (raw copies, and custom form attachments unless `$withAttachments`), to filter rows that
     * reference documents by a string id (log entries). No parameter.
     */
    public function hiddenIdsDql(bool $withAttachments): string
    {
        return \sprintf("SELECT CONCAT(hd.id, '') FROM %s hd WHERE %s", Document::class, $this->hiddenCondition($withAttachments, 'hd', 'ha'));
    }

    /**
     * Like hiddenIdsDql(), for the ids of the translations of these documents.
     */
    public function hiddenTranslationIdsDql(bool $withAttachments): string
    {
        return \sprintf("SELECT CONCAT(ht.id, '') FROM %s ht JOIN ht.document htd WHERE %s", DocumentTranslation::class, $this->hiddenCondition($withAttachments, 'htd', 'hta'));
    }

    private function hiddenCondition(bool $withAttachments, string $alias, string $prefix): string
    {
        return $alias.'.raw = true'.($withAttachments ? '' : ' OR NOT '.$this->notAttachmentCondition($alias, $prefix));
    }

    /**
     * The document is not a custom form attachment as DocumentVoter sees it
     * (Document::getCustomFormAttachmentAnswers()): neither a private document linked to an
     * answer, nor a document derived from one (its `original`). The third case, the raw copy of
     * an attachment, is never listed (raw copies are excluded).
     */
    private function notAttachmentCondition(string $alias, string $prefix): string
    {
        return \sprintf(
            '(%1$s.id NOT IN (%2$s) AND (%1$s.original IS NULL OR IDENTITY(%1$s.original) NOT IN (%3$s)))',
            $alias,
            $this->attachmentIdsDql($prefix.'s'),
            $this->attachmentIdsDql($prefix.'o'),
        );
    }

    /**
     * DQL of the ids of private documents linked to a custom form answer (attachments).
     */
    private function attachmentIdsDql(string $alias): string
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select($alias.'d.id')
            ->from(CustomFormFieldAttribute::class, $alias)
            ->innerJoin($alias.'.documents', $alias.'d')
            ->andWhere($alias.'d.private = true')
            ->getDQL();
    }
}
