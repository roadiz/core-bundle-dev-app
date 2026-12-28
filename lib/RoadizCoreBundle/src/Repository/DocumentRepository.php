<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\SimpleQueryBuilder;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Model\DocumentDto;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceQueries;
use RZ\Roadiz\Documents\Repository\DocumentRepositoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<Document>
 *
 * @implements DocumentRepositoryInterface<Document>
 *
 * @final not declared final so it can be mocked
 */
class DocumentRepository extends EntityRepository implements DocumentRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
        private readonly EntityReferenceQueries $entityReferenceQueries,
    ) {
        parent::__construct($registry, Document::class, $dispatcher);
    }

    /**
     * Get a document with its translation id.
     *
     * @throws NonUniqueResultException
     */
    public function findOneByDocumentTranslationId(int $id): ?Document
    {
        $qb = $this->createQueryBuilder('d');
        $qb->select('d, dt')
            ->innerJoin('d.documentTranslations', 'dt')
            ->andWhere($qb->expr()->eq('dt.id', ':id'))
            ->setParameter(':id', $id)
            ->setMaxResults(1);

        return $qb->getQuery()->getOneOrNullResult();
    }

    protected function getCustomFormSubmittedBeforeQueryBuilder(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d');

        return $qb->innerJoin('d.customFormFieldAttributes', 'cffa')
            ->innerJoin('cffa.customFormAnswer', 'cfa')
            ->andWhere($qb->expr()->eq('cfa.customForm', ':customForm'))
            ->andWhere($qb->expr()->lte('cfa.submittedAt', ':submittedAt'));
    }

    /**
     * @return array<Document>
     */
    public function findByCustomFormSubmittedBefore(CustomForm $customForm, \DateTime $submittedAt): array
    {
        $qb = $this->getCustomFormSubmittedBeforeQueryBuilder()
            ->setParameter(':customForm', $customForm)
            ->setParameter(':submittedAt', $submittedAt);

        return $qb->getQuery()->getResult();
    }

    /**
     * Add a folder filtering to queryBuilder.
     */
    protected function filterByFolder(array &$criteria, QueryBuilder $qb, string $prefix = 'd'): void
    {
        if (!key_exists('folders', $criteria)) {
            return;
        }
        /*
         * Do not filter if folder is null
         */
        if (is_null($criteria['folders'])) {
            return;
        }

        if (is_array($criteria['folders']) || $criteria['folders'] instanceof Collection) {
            /*
             * Do not filter if folder array is empty.
             */
            if (0 === count($criteria['folders'])) {
                return;
            }
            if (
                key_exists('folderExclusive', $criteria)
                && true === $criteria['folderExclusive']
            ) {
                // To get an exclusive folder filter
                // we need to filter against each folder id
                // and to inner join with a different alias for each folder
                // with AND operator
                foreach ($criteria['folders'] as $index => $folder) {
                    if ($folder instanceof Folder) {
                        $alias = 'fd'.$index;
                        $qb->innerJoin($prefix.'.folders', $alias);
                        $qb->andWhere($qb->expr()->eq($alias.'.id', $folder->getId()));
                    }
                }
                unset($criteria['folderExclusive']);
                unset($criteria['folders']);
            } else {
                $qb->innerJoin(
                    $prefix.'.folders',
                    'fd',
                    'WITH',
                    'fd.id IN (:folders)'
                );
            }
        } else {
            $qb->innerJoin(
                $prefix.'.folders',
                'fd',
                'WITH',
                'fd.id = :folders'
            );
        }
    }

    /**
     * Reimplementing findBy features… with extra things.
     *
     * * key => array('<=', $value)
     * * key => array('<', $value)
     * * key => array('>=', $value)
     * * key => array('>', $value)
     * * key => array('BETWEEN', $value, $value)
     * * key => array('LIKE', $value)
     * * key => array('NOT IN', $array)
     * * key => 'NOT NULL'
     *
     * You can filter with translations relation, examples:
     *
     * * `translation => $object`
     * * `translation.locale => 'fr_FR'`
     */
    protected function filterByCriteria(array &$criteria, QueryBuilder $qb): void
    {
        $simpleQB = new SimpleQueryBuilder($qb);
        /*
         * Reimplementing findBy features…
         */
        foreach ($criteria as $key => $value) {
            if ('folders' == $key || 'folderExclusive' == $key) {
                continue;
            }

            /*
             * compute prefix for
             * filtering node, and sources relation fields
             */
            $prefix = 'd.';

            // Dots are forbidden in field definitions
            $baseKey = $simpleQB->getParameterKey($key);
            /*
             * Search in translation fields
             */
            if (str_contains((string) $key, 'translation.')) {
                $prefix = 't.';
                $key = str_replace('translation.', '', $key);
            } elseif (str_contains((string) $key, 'documentTranslations.')) {
                /*
                 * Search in translation fields
                 */
                $prefix = 'dt.';
                $key = str_replace('documentTranslations.', '', $key);
            } elseif ('translation' == $key) {
                $prefix = 'dt.';
            }

            $qb->andWhere($simpleQB->buildExpressionWithoutBinding($value, $prefix, $key, $baseKey));
        }
    }

    #[\Override]
    protected function createSearchBy(
        string $pattern,
        QueryBuilder $qb,
        array &$criteria = [],
        string $alias = EntityRepository::DEFAULT_ALIAS,
    ): QueryBuilder {
        $this->filterByFolder($criteria, $qb, $alias);
        $this->applyFilterByFolder($criteria, $qb);
        $this->classicLikeComparison($pattern, $qb, $alias);

        /*
         * Search in translations
         */
        $qb->leftJoin($alias.'.documentTranslations', 'dt');
        $criteriaFields = [];

        foreach (self::getSearchableColumnsNames($this->getEntityManager()->getClassMetadata(DocumentTranslation::class)) as $field) {
            $criteriaFields[$field] = '%'.strip_tags(\mb_strtolower($pattern)).'%';
        }

        foreach ($criteriaFields as $key => $value) {
            $fullKey = sprintf('LOWER(%s)', 'dt.'.$key);
            $qb->orWhere($qb->expr()->like($fullKey, $qb->expr()->literal($value)));
        }

        return $this->prepareComparisons($criteria, $qb, $alias);
    }

    /**
     * Bind parameters to generated query.
     */
    #[\Override]
    protected function applyFilterByCriteria(array &$criteria, QueryBuilder $qb): void
    {
        /*
         * Reimplementing findBy features…
         */
        $simpleQB = new SimpleQueryBuilder($qb);
        foreach ($criteria as $key => $value) {
            if ('folders' == $key || 'folderExclusive' == $key) {
                continue;
            }
            $simpleQB->bindValue($key, $value);
        }
    }

    /**
     * Bind tag parameter to final query.
     */
    protected function applyFilterByFolder(array &$criteria, QueryBuilder $qb): void
    {
        if (key_exists('folders', $criteria)) {
            if ($criteria['folders'] instanceof Folder) {
                $qb->setParameter('folders', $criteria['folders']->getId());
            } elseif (is_array($criteria['folders']) || $criteria['folders'] instanceof Collection) {
                if (count($criteria['folders']) > 0) {
                    $qb->setParameter('folders', $criteria['folders']);
                }
            } elseif (is_integer($criteria['folders'])) {
                $qb->setParameter('folders', (int) $criteria['folders']);
            }
            unset($criteria['folders']);
        }
    }

    /**
     * @deprecated
     */
    protected function applyTranslationByFolder(
        QueryBuilder $qb,
        ?TranslationInterface $translation = null,
    ): void {
        if (null !== $translation) {
            $qb->setParameter('translation', $translation);
        }
    }

    /**
     * Restrict documents to their copyright valid datetime range or null.
     */
    public function alterQueryBuilderWithCopyrightLimitations(QueryBuilder $qb, string $alias = 'd'): QueryBuilder
    {
        return $qb->andWhere($qb->expr()->orX(
            $qb->expr()->isNull($alias.'.copyrightValidSince'),
            $qb->expr()->lte($alias.'.copyrightValidSince', ':now')
        ))->andWhere($qb->expr()->orX(
            $qb->expr()->isNull($alias.'.copyrightValidUntil'),
            $qb->expr()->gte($alias.'.copyrightValidUntil', ':now')
        ))->setParameter(':now', new \DateTime());
    }

    /**
     * Create filters according to any translation criteria OR argument.
     */
    protected function filterByTranslation(array &$criteria, QueryBuilder $qb, ?TranslationInterface $translation = null): void
    {
        if (
            isset($criteria['translation'])
            || isset($criteria['translation.locale'])
            || isset($criteria['translation.id'])
        ) {
            $qb->leftJoin('d.documentTranslations', 'dt');
            $qb->leftJoin('dt.translation', 't');
        } elseif (null !== $translation) {
            /*
             * With a given translation
             */
            $qb->leftJoin(
                'd.documentTranslations',
                'dt',
                'WITH',
                'dt.translation = :translation'
            );
        } else {
            /*
             * With a null translation, just take the default one optionally
             * Using left join instead of inner join.
             */
            $qb->leftJoin('d.documentTranslations', 'dt');
            $qb->leftJoin(
                'dt.translation',
                't',
                'WITH',
                't.defaultTranslation = true'
            );
        }
    }

    /**
     * This method allows to pre-filter Documents with a given translation.
     */
    protected function getContextualQueryWithTranslation(
        array &$criteria,
        ?array $orderBy = null,
        ?int $limit = null,
        ?int $offset = null,
        ?TranslationInterface $translation = null,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('d');
        $qb->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->setParameter('raw', false);

        /*
         * Filtering by tag
         */
        $this->filterByTranslation($criteria, $qb, $translation);
        $this->filterByFolder($criteria, $qb);
        $this->filterByCriteria($criteria, $qb);

        // Add ordering
        if (null !== $orderBy) {
            foreach ($orderBy as $key => $value) {
                $qb->addOrderBy('d.'.$key, $value);
            }
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }
        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        return $qb;
    }

    #[\Override]
    public function findOneByHashAndAlgorithm(string $hash, string $hashAlgorithm): ?Document
    {
        $qb = $this->createQueryBuilder('d');
        $qb->andWhere($qb->expr()->eq('d.fileHash', ':hash'))
            ->andWhere($qb->expr()->eq('d.fileHashAlgorithm', ':hashAlgorithm'))
            ->setParameter(':hash', $hash)
            ->setParameter(':hashAlgorithm', $hashAlgorithm)
            ->setMaxResults(1);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * This method allows to pre-filter Documents with a given translation.
     */
    protected function getCountContextualQueryWithTranslation(
        array &$criteria,
        ?TranslationInterface $translation = null,
    ): QueryBuilder {
        $qb = $this->getContextualQueryWithTranslation($criteria, null, null, null, $translation);

        return $qb->select($qb->expr()->countDistinct('d.id'));
    }

    /**
     * Just like the findBy method but with relational criteria.
     *
     * @param int|null $limit
     * @param int|null $offset
     */
    #[\Override]
    public function findBy(
        array $criteria,
        ?array $orderBy = null,
        $limit = null,
        $offset = null,
        ?TranslationInterface $translation = null,
    ): array {
        $qb = $this->getContextualQueryWithTranslation(
            $criteria,
            $orderBy,
            $limit,
            $offset,
            $translation
        );

        $this->dispatchQueryBuilderEvent($qb, $this->getEntityName());
        $this->applyFilterByFolder($criteria, $qb);
        $this->applyFilterByCriteria($criteria, $qb);
        $query = $qb->getQuery();
        $this->dispatchQueryEvent($query);

        if (
            null !== $limit
            && null !== $offset
        ) {
            /*
             * We need to use Doctrine paginator
             * if a limit is set because of the default inner join
             */
            return array_values((new Paginator($query))->getIterator()->getArrayCopy());
        }

        return array_values($query->getResult());
    }

    /**
     * Just like the findOneBy method but with relational criteria.
     *
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function findOneBy(
        array $criteria,
        ?array $orderBy = null,
        ?TranslationInterface $translation = null,
    ): ?Document {
        $qb = $this->getContextualQueryWithTranslation(
            $criteria,
            $orderBy,
            1,
            0,
            $translation
        );

        $this->dispatchQueryBuilderEvent($qb, $this->getEntityName());
        $this->applyFilterByFolder($criteria, $qb);
        $this->applyFilterByCriteria($criteria, $qb);
        $query = $qb->getQuery();
        $this->dispatchQueryEvent($query);

        return $query->getOneOrNullResult();
    }

    /**
     * Just like the countBy method but with relational criteria.
     *
     * @param Criteria|mixed|array $criteria
     *
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    #[\Override]
    public function countBy(
        mixed $criteria,
        ?TranslationInterface $translation = null,
    ): int {
        if ($criteria instanceof Criteria) {
            $collection = $this->matching($criteria);

            return $collection->count();
        } elseif (\is_array($criteria)) {
            $query = $this->getCountContextualQueryWithTranslation(
                $criteria,
                $translation
            );

            $this->dispatchQueryBuilderEvent($query, $this->getEntityName());
            $this->applyFilterByFolder($criteria, $query);
            $this->applyFilterByCriteria($criteria, $query);

            return (int) $query->getQuery()->getSingleScalarResult();
        }

        return 0;
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findOneDisplayableByNodeSource(
        NodesSources|int $nodeSource,
        TranslationInterface|int $translation,
    ): ?Document {
        $qb = $this->createQueryBuilder('d');
        $qb->addSelect('dt')
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->innerJoin('d.nodesSourcesByFields', 'nsf', 'WITH', 'nsf.nodeSource = :nodeSource')
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->andWhere($qb->expr()->in('d.mimeType', ':mimeType'))
            ->setParameter('nodeSource', $nodeSource)
            ->setParameter('translation', $translation)
            ->setParameter('raw', false)
            ->setParameter('mimeType', ['image/webp', 'image/jpeg', 'image/png', 'image/gif', 'image/svg+xml'])
            ->setMaxResults(1)
            ->setCacheable(true);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findOneDisplayableDtoByNodeSource(
        NodesSources|int $nodeSource,
    ): ?DocumentDto {
        $qb = $this->createQueryBuilder('d');
        $qb->select(sprintf(
            'NEW %s(
                    d.id,
                    d.filename,
                    d.mimeType,
                    d.private,
                    d.raw,
                    d.imageWidth,
                    d.imageHeight,
                    d.mediaDuration,
                    d.embedId,
                    d.embedPlatform,
                    d.imageAverageColor,
                    d.folder,
                    d.imageCropAlignment,
                    d.hotspot,
                    nsf.imageCropAlignment,
                    nsf.hotspot,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    d.filesize,
                    d.copyrightValidSince,
                    d.copyrightValidUntil
                )',
            DocumentDto::class
        ))
            ->innerJoin('d.nodesSourcesByFields', 'nsf', 'WITH', 'nsf.nodeSource = :nodeSource')
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->andWhere($qb->expr()->eq('d.private', ':private'))
            ->andWhere($qb->expr()->in('d.mimeType', ':mimeType'))
            ->setParameter('nodeSource', $nodeSource)
            ->setParameter('raw', false)
            ->setParameter('private', false)
            ->setParameter('nullValue', null)
            ->setParameter('mimeType', ['image/webp', 'image/jpeg', 'image/png', 'image/gif', 'image/svg+xml'])
            ->setMaxResults(1)
            ->setCacheable(true);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * @return array<Document>
     *
     * @deprecated Use findByNodeSourceAndFieldName instead
     */
    public function findByNodeSourceAndField(
        NodesSources $nodeSource,
        NodeTypeFieldInterface $field,
    ): array {
        $qb = $this->createQueryBuilder('d');
        $qb->addSelect('dt')
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->innerJoin('d.nodesSourcesByFields', 'nsf', 'WITH', 'nsf.nodeSource = :nodeSource')
            ->andWhere($qb->expr()->eq('nsf.fieldName', ':fieldName'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->addOrderBy('nsf.position', 'ASC')
            ->setParameter('fieldName', $field->getName())
            ->setParameter('nodeSource', $nodeSource)
            ->setParameter('translation', $nodeSource->getTranslation())
            ->setParameter('raw', false)
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return array<Document>
     */
    public function findByNodeSourceAndFieldName(
        NodesSources $nodeSource,
        string $fieldName,
    ): array {
        $qb = $this->createQueryBuilder('d');
        $qb->addSelect('dt')
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->innerJoin('d.nodesSourcesByFields', 'nsf', 'WITH', 'nsf.nodeSource = :nodeSource')
            ->andWhere($qb->expr()->eq('nsf.fieldName', ':fieldName'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->addOrderBy('nsf.position', 'ASC')
            ->setParameter('fieldName', $fieldName)
            ->setParameter('nodeSource', $nodeSource)
            ->setParameter('translation', $nodeSource->getTranslation())
            ->setParameter('raw', false)
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return array<DocumentDto>
     */
    public function findDocumentDtoByNodeSourceAndFieldName(
        NodesSources $nodeSource,
        string $fieldName,
    ): array {
        $qb = $this->createQueryBuilder('d');
        $qb->select($this->getNodeSourceDocumentDtoSelect())
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->innerJoin('d.nodesSourcesByFields', 'nsf', 'WITH', 'nsf.nodeSource = :nodeSource')
            ->andWhere($qb->expr()->eq('nsf.fieldName', ':fieldName'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->addOrderBy('nsf.position', 'ASC')
            ->setParameter('fieldName', $fieldName)
            ->setParameter('nodeSource', $nodeSource)
            ->setParameter('translation', $nodeSource->getTranslation())
            ->setParameter('raw', false)
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    /**
     * Batch version of findDocumentDtoByNodeSourceAndFieldName(), for several node-sources
     * sharing the same translation.
     *
     * @param array<int|string> $nodeSourceIds
     * @param array<string>     $fieldNames
     *
     * @return array<int|string, array<string, array<DocumentDto>>> DocumentDto lists indexed by node-source ID and field name, in position order
     */
    public function findDocumentDtoByNodeSourceIdsAndFieldNames(
        array $nodeSourceIds,
        array $fieldNames,
        TranslationInterface $translation,
    ): array {
        if ([] === $nodeSourceIds || [] === $fieldNames) {
            return [];
        }

        $qb = $this->createQueryBuilder('d');
        $qb->select($this->getNodeSourceDocumentDtoSelect())
            ->addSelect('IDENTITY(nsf.nodeSource) AS nodeSourceId', 'nsf.fieldName AS fieldName')
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->innerJoin('d.nodesSourcesByFields', 'nsf')
            ->andWhere($qb->expr()->in('nsf.nodeSource', ':nodeSourceIds'))
            ->andWhere($qb->expr()->in('nsf.fieldName', ':fieldNames'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->addOrderBy('nsf.position', 'ASC')
            ->setParameter('nodeSourceIds', array_values($nodeSourceIds))
            ->setParameter('fieldNames', array_values($fieldNames))
            ->setParameter('translation', $translation)
            ->setParameter('raw', false);

        $documents = [];
        /** @var array{0: DocumentDto, nodeSourceId: int|string, fieldName: string} $row */
        foreach ($qb->getQuery()->getResult() as $row) {
            $documents[$row['nodeSourceId']][$row['fieldName']][] = $row[0];
        }

        return $documents;
    }

    private function getNodeSourceDocumentDtoSelect(): string
    {
        return sprintf(
            'NEW %s(
                    d.id,
                    d.filename,
                    d.mimeType,
                    d.private,
                    d.raw,
                    d.imageWidth,
                    d.imageHeight,
                    d.mediaDuration,
                    d.embedId,
                    d.embedPlatform,
                    d.imageAverageColor,
                    d.folder,
                    d.imageCropAlignment,
                    d.hotspot,
                    nsf.imageCropAlignment,
                    nsf.hotspot,
                    dt.name,
                    dt.description,
                    dt.copyright,
                    dt.externalUrl,
                    d.filesize,
                    d.copyrightValidSince,
                    d.copyrightValidUntil
                )',
            DocumentDto::class
        );
    }

    /**
     * DTO version of DocumentFinder::findAllByFilenames(), without hydrating entities.
     *
     * @param array<string> $filenames
     *
     * @return array<DocumentDto>
     */
    public function findDtoByFilenames(array $filenames): array
    {
        if ([] === $filenames) {
            return [];
        }

        $qb = $this->createQueryBuilder('d');
        $qb->select($this->getDocumentDtoSelect())
            ->andWhere($qb->expr()->in('d.filename', ':filenames'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->setParameter('filenames', array_values($filenames))
            ->setParameter('raw', false)
            ->setParameter('nullValue', null);

        return $qb->getQuery()->getResult();
    }

    /**
     * DocumentDto select without node-source data, translated fields from the `dt` join
     * with a whole-row fallback on the `dtd` (default translation) join, like DocumentEnricher.
     */
    private function getTranslatedDocumentDtoSelect(): string
    {
        return sprintf(
            'NEW %s(
                    d.id,
                    d.filename,
                    d.mimeType,
                    d.private,
                    d.raw,
                    d.imageWidth,
                    d.imageHeight,
                    d.mediaDuration,
                    d.embedId,
                    d.embedPlatform,
                    d.imageAverageColor,
                    d.folder,
                    d.imageCropAlignment,
                    d.hotspot,
                    :nullValue,
                    :nullValue,
                    CASE WHEN dt.id IS NOT NULL THEN dt.name ELSE dtd.name END,
                    CASE WHEN dt.id IS NOT NULL THEN dt.description ELSE dtd.description END,
                    CASE WHEN dt.id IS NOT NULL THEN dt.copyright ELSE dtd.copyright END,
                    CASE WHEN dt.id IS NOT NULL THEN dt.externalUrl ELSE dtd.externalUrl END,
                    d.filesize,
                    d.copyrightValidSince,
                    d.copyrightValidUntil
                )',
            DocumentDto::class
        );
    }

    /**
     * DocumentDto select without node-source and translation data.
     */
    private function getDocumentDtoSelect(): string
    {
        return sprintf(
            'NEW %s(
                    d.id,
                    d.filename,
                    d.mimeType,
                    d.private,
                    d.raw,
                    d.imageWidth,
                    d.imageHeight,
                    d.mediaDuration,
                    d.embedId,
                    d.embedPlatform,
                    d.imageAverageColor,
                    d.folder,
                    d.imageCropAlignment,
                    d.hotspot,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    :nullValue,
                    d.filesize,
                    d.copyrightValidSince,
                    d.copyrightValidUntil
                )',
            DocumentDto::class
        );
    }

    /**
     * Translated fields come from $translation, falling back to the default translation.
     *
     * @throws NonUniqueResultException
     */
    public function findFirstThumbnailDtoBy(
        int|string $originalDocumentId,
        ?TranslationInterface $translation = null,
    ): ?DocumentDto {
        $qb = $this->createQueryBuilder('d');
        $qb->select($this->getTranslatedDocumentDtoSelect())
            ->leftJoin('d.documentTranslations', 'dt', 'WITH', 'dt.translation = :translation')
            ->leftJoin(Translation::class, 'td', 'WITH', 'td.defaultTranslation = true')
            ->leftJoin('d.documentTranslations', 'dtd', 'WITH', 'dtd.translation = td')
            ->andWhere($qb->expr()->eq('d.original', ':original'))
            ->andWhere($qb->expr()->eq('d.raw', ':raw'))
            ->setParameter('original', $originalDocumentId)
            ->setParameter('translation', $translation)
            ->setParameter('raw', false)
            ->setParameter('nullValue', null)
            ->setMaxResults(1)
            ->setCacheable(true);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Find documents used as Settings.
     *
     * @return array<Document>
     */
    public function findAllSettingDocuments(): array
    {
        $query = $this->getEntityManager()->createQuery('
            SELECT d FROM RZ\Roadiz\CoreBundle\Entity\Document d
            WHERE d.id IN (
                SELECT s.value FROM RZ\Roadiz\CoreBundle\Entity\Setting s
                WHERE s.type = :type
            ) AND d.raw = :raw
        ')->setParameter('type', FieldType::DOCUMENTS_T)
            ->setParameter('raw', false);

        return $query->getResult();
    }

    /**
     * Find all unused document.
     *
     * @return array<Document>
     */
    #[\Override]
    public function findAllUnused(): array
    {
        return $this->getAllUnusedQueryBuilder()->getQuery()->getResult();
    }

    /**
     * @return array<int>
     */
    public function getAllDocumentsIdUsedInSettings(): array
    {
        $qb2 = $this->getEntityManager()->createQueryBuilder();

        /*
         * Get documents used by settings
         */
        $qb2->select('s.value')
            ->from(Setting::class, 's')
            ->andWhere($qb2->expr()->eq('s.type', ':type'))
            ->andWhere($qb2->expr()->isNotNull('s.value'))
            ->setParameter('type', FieldType::DOCUMENTS_T);

        $subQuery = $qb2->getQuery();
        $array = $subQuery->getScalarResult();
        $idArray = [];

        foreach ($array as $value) {
            $idArray[] = (int) $value['value'];
        }

        return $idArray;
    }

    /**
     * Ids, among `$ids`, of the documents a declared reference (EntityReferenceProviderInterface)
     * or a setting uses. Derived documents (thumbnails) are not "used" by their original here.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function findUsedIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $used = [
            ...array_keys($this->entityReferenceQueries->countReferrers(Document::class, $ids)),
            ...$this->getAllDocumentsIdUsedInSettings(),
        ];

        return array_values(array_filter($ids, fn (int $id) => \in_array($id, $used, true)));
    }

    /**
     * Unused documents, neither raw copies nor derived documents (see unusedCondition()).
     */
    public function getAllUnusedQueryBuilder(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d')
            ->andWhere('d.raw = false');

        return $qb->andWhere($this->unusedCondition($qb, 'd'));
    }

    /**
     * DQL condition on the document aliased `$alias` in `$qb`: it is not derived from another
     * document (a thumbnail), no declared reference uses it (EntityReferenceProviderInterface)
     * and no setting stores it. Sets the `documentReferenceSettingType` parameter on `$qb`.
     * Raw copies are not excluded: callers do it.
     */
    public function unusedCondition(QueryBuilder $qb, string $alias): string
    {
        $conditions = [
            $alias.'.original IS NULL',
            $this->entityReferenceQueries->unusedCondition($alias, Document::class),
        ];
        // Settings store document ids in their value, not in an association.
        $conditions[] = \sprintf(
            '%1$s.id NOT IN (SELECT %2$s.value FROM %3$s %2$s WHERE %2$s.type = :documentReferenceSettingType AND %2$s.value IS NOT NULL)',
            $alias,
            $alias.'_refs',
            Setting::class,
        );
        $qb->setParameter('documentReferenceSettingType', FieldType::DOCUMENTS_T);

        return '('.implode(' AND ', $conditions).')';
    }

    /**
     * @return Document[]
     */
    #[\Override]
    public function findAllWithoutFileHash(): array
    {
        $qb = $this->createQueryBuilder('d');

        return $qb->andWhere($qb->expr()->isNull('d.fileHash'))
            ->getQuery()
            ->getResult();
    }

    public function getDuplicatesQueryBuilder(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d2');
        $qb->select('d2.fileHash')
            ->addGroupBy('d2.fileHash')
            ->addGroupBy('d2.fileHashAlgorithm')
            ->andWhere($qb->expr()->eq('d2.raw', ':raw'))
            ->andHaving($qb->expr()->gt($qb->expr()->count('d2.fileHash'), 1))
            ->andHaving($qb->expr()->gt($qb->expr()->count('d2.fileHashAlgorithm'), 1));

        $qb2 = $this->createQueryBuilder('d');
        $qb2->andWhere($qb2->expr()->in('d.fileHash', $qb->getDQL()))
            ->setParameter(':raw', false)
            ->addOrderBy('d.fileHashAlgorithm', 'ASC')
            ->addOrderBy('d.fileHash', 'ASC')
        ;

        return $qb2;
    }

    /**
     * @return array<Document>
     */
    #[\Override]
    public function findDuplicates(): array
    {
        return $this->getDuplicatesQueryBuilder()->getQuery()->getResult();
    }

    /**
     * Ids of public documents that are a thumbnail (original) or a raw copy (downscaled document) of a
     * private document, or of a document selected here (derivatives of derivatives are included), and
     * that no node-source, tag, attribute or setting uses, nor their raw copy (Document::setPrivate()
     * also makes the raw copy private). Used to make legacy public derivatives private.
     *
     * @return array<int>
     */
    public function findUnusedPublicDerivativeIdsOfPrivateDocuments(): array
    {
        $settingIds = [0, ...$this->getAllDocumentsIdUsedInSettings()];
        $ids = [];
        do {
            // Seeded with 0 (never an id): DQL does not accept an empty IN list.
            $selected = [0, ...$ids];
            $found = $this->createQueryBuilder('d')
                ->select('DISTINCT d.id')
                ->leftJoin('d.original', 'o')
                ->leftJoin('d.downscaledDocuments', 's')
                ->leftJoin('d.rawDocument', 'r')
                ->andWhere('d.private = false')
                // Only documents with a file: the private flag change moves it.
                ->andWhere('d.filename IS NOT NULL')
                ->andWhere('d.filename <> \'\'')
                ->andWhere('d.id NOT IN (:selected)')
                ->andWhere('o.private = true OR o.id IN (:selected) OR s.private = true OR s.id IN (:selected)')
                ->andWhere('d.nodesSourcesByFields IS EMPTY')
                ->andWhere('d.tagTranslations IS EMPTY')
                ->andWhere('d.attributeDocuments IS EMPTY')
                ->andWhere('d.id NOT IN (:settingIds)')
                ->andWhere('r.id IS NULL OR (r.nodesSourcesByFields IS EMPTY AND r.tagTranslations IS EMPTY AND r.attributeDocuments IS EMPTY AND r.id NOT IN (:settingIds))')
                ->setParameter('selected', $selected)
                ->setParameter('settingIds', $settingIds)
                ->getQuery()
                ->getSingleColumnResult();
            $ids = [...$ids, ...array_map(intval(...), $found)];
        } while ([] !== $found);

        return $ids;
    }

    /**
     * Ids of the other public derivatives of private documents: used elsewhere, to review by hand.
     *
     * @param array<int> $excludedIds derivatives already selected by findUnusedPublicDerivativeIdsOfPrivateDocuments()
     *
     * @return array<int>
     */
    public function findUsedPublicDerivativeIdsOfPrivateDocuments(array $excludedIds): array
    {
        $excludedIds = [0, ...$excludedIds];

        return array_map(intval(...), $this->createQueryBuilder('d')
            ->select('DISTINCT d.id')
            ->leftJoin('d.original', 'o')
            ->leftJoin('d.downscaledDocuments', 's')
            ->andWhere('d.private = false')
            ->andWhere('d.id NOT IN (:excludedIds)')
            ->andWhere('o.private = true OR o.id IN (:excludedIds) OR s.private = true OR s.id IN (:excludedIds)')
            ->setParameter('excludedIds', $excludedIds)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Public documents linked to custom form answers, with their answer id.
     *
     * @param array<int> $excludedIds
     *
     * @return list<array{id: int, answer: int|string|null}>
     */
    public function findPublicCustomFormAnswerDocumentIds(array $excludedIds = []): array
    {
        /** @var list<array{id: int, answer: int|string|null}> $results */
        $results = $this->createQueryBuilder('d')
            ->select('DISTINCT d.id AS id, IDENTITY(a.customFormAnswer) AS answer')
            ->innerJoin('d.customFormFieldAttributes', 'a')
            ->andWhere('d.private = false')
            ->andWhere('d.id NOT IN (:excludedIds)')
            ->setParameter('excludedIds', [0, ...$excludedIds])
            ->getQuery()
            ->getArrayResult();

        return $results;
    }

    /**
     * Thumbnails of a document, private ones included (unlike Document::getThumbnails()).
     *
     * @return array<Document>
     */
    public function findThumbnailsIncludingPrivate(Document $original): array
    {
        return $this->createQueryBuilder('d')
            ->andWhere('d.original = :original')
            ->setParameter('original', $original)
            ->getQuery()
            ->getResult();
    }

    /**
     * Documents by ids, raw documents excluded as with findBy().
     *
     * @param array<int> $ids
     *
     * @return list<Document>
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->findBy(['id' => $ids]);
    }

    /**
     * The document already imported from an embed platform media.
     */
    public function findOneByEmbed(string $embedId, string $embedPlatform): ?Document
    {
        return $this->findOneBy(['embedId' => $embedId, 'embedPlatform' => $embedPlatform]);
    }

    /**
     * Documents by ids, raw documents included (unlike findBy()).
     *
     * @param array<int> $ids
     *
     * @return array<Document>
     */
    public function findByIdsIncludingRaw(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('d')
            ->andWhere('d.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
