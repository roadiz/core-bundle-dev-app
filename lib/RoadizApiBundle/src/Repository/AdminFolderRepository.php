<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;

/**
 * Folder queries of the administration API.
 *
 * @extends ServiceEntityRepository<Folder>
 *
 * @internal
 */
final class AdminFolderRepository extends ServiceEntityRepository
{
    /** Sortable folder fields. */
    public const array ORDER_FIELDS = ['id', 'folderName', 'position', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Folder::class);
    }

    /**
     * Sorted folder list, with a unique tiebreaker (id) for a stable pagination. FolderVoter::READ
     * of Core only needs ROLE_ACCESS_DOCUMENTS (required by the operation): no restriction here.
     * `missingTranslation`: without a name in this translation, as AdminFolder::nameLocaleOf() (no translation, null or
     * empty name).
     *
     * @param array{search?: string, parent?: int, root?: true, missingTranslation?: int, visible?: bool, locked?: bool} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>                                                          $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('f');

        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(ft.folder)')
                ->from(FolderTranslation::class, 'ft')
                ->andWhere('LOWER(ft.name) LIKE :search');
            $qb->andWhere($qb->expr()->orX('LOWER(f.folderName) LIKE :search', $qb->expr()->in('f.id', $translations->getDQL())))
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        if (isset($filters['parent'])) {
            $qb->andWhere('IDENTITY(f.parent) = :parent')->setParameter('parent', $filters['parent']);
        }
        if (isset($filters['root'])) {
            $qb->andWhere('f.parent IS NULL');
        }
        if (isset($filters['missingTranslation'])) {
            // LENGTH(): a blank name equals an empty one in some collations.
            $qb->andWhere(\sprintf('NOT EXISTS (SELECT mt.id FROM %s mt WHERE mt.folder = f AND IDENTITY(mt.translation) = :missingTranslation AND LENGTH(mt.name) > 0)', FolderTranslation::class))
                ->setParameter('missingTranslation', $filters['missingTranslation']);
        }
        foreach (['visible', 'locked'] as $flag) {
            if (isset($filters[$flag])) {
                $qb->andWhere(\sprintf('f.%1$s = :%1$s', $flag))->setParameter($flag, $filters[$flag]);
            }
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('f.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('f.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Folders matching `$search` as the `search` filter of createAdminListQueryBuilder(), most
     * recently updated first.
     *
     * @return array{list<Folder>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $paginator = new Paginator(
            $this->createAdminListQueryBuilder(['search' => $search], ['updatedAt' => 'DESC'])
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->getQuery(),
            false,
        );

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Number of children of each parent.
     *
     * @param list<int> $parentIds
     *
     * @return array<int, int> count by parent id, parents without children omitted
     */
    public function countChildren(array $parentIds): array
    {
        if ([] === $parentIds) {
            return [];
        }
        $rows = $this->createQueryBuilder('f')
            ->select('IDENTITY(f.parent) AS parent', 'COUNT(f.id) AS children')
            ->andWhere('IDENTITY(f.parent) IN (:parents)')
            ->setParameter('parents', $parentIds)
            ->groupBy('f.parent')
            ->getQuery()
            ->getScalarResult();

        return array_combine(
            array_map(fn (array $row) => (int) $row['parent'], $rows),
            array_map(fn (array $row) => (int) $row['children'], $rows),
        );
    }

    /**
     * First children of each given parent, at most `$perParent` per parent, with their
     * translations, sorted by position then id. One ranking query (window function) and one
     * entity query, whatever the number of parents.
     *
     * @param list<int> $parentIds
     *
     * @return list<Folder>
     */
    public function findChildren(array $parentIds, int $perParent): array
    {
        if ([] === $parentIds) {
            return [];
        }

        // DQL has no window function: rank the children in SQL, then load the first ones.
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM (
                SELECT f.id, ROW_NUMBER() OVER (PARTITION BY f.parent_id ORDER BY f.position, f.id) AS child_rank
                FROM folders f
                WHERE f.parent_id IN (:parents)
            ) ranked WHERE child_rank <= :perParent',
            ['parents' => $parentIds, 'perParent' => $perParent],
            ['parents' => ArrayParameterType::INTEGER, 'perParent' => ParameterType::INTEGER],
        );
        if ([] === $ids) {
            return [];
        }

        /** @var list<Folder> $children */
        $children = $this->createQueryBuilder('f')
            ->addSelect('ft', 'ftt')
            ->leftJoin('f.translatedFolders', 'ft')
            ->leftJoin('ft.translation', 'ftt')
            ->andWhere('f.id IN (:ids)')
            ->setParameter('ids', array_map(intval(...), $ids))
            ->addOrderBy('f.position', 'ASC')
            ->addOrderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $children;
    }
}
