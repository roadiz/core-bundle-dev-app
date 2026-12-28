<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;

/**
 * Tag queries of the administration API.
 *
 * @extends ServiceEntityRepository<Tag>
 *
 * @internal
 */
final class AdminTagRepository extends ServiceEntityRepository
{
    /** @use FindByIdsTrait<Tag> */
    use FindByIdsTrait;

    /** Sortable tag fields. */
    public const array ORDER_FIELDS = ['id', 'tagName', 'position', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tag::class);
    }

    /**
     * Sorted tag list, with a unique tiebreaker (id) for a stable pagination. TagVoter::READ of
     * Core only needs ROLE_ACCESS_TAGS (required by the operation): no restriction here.
     * `missingTranslation`: without a name in this translation, as AdminTag::nameLocaleOf() (no translation, null or
     * empty name).
     *
     * @param array{search?: string, parent?: int, root?: true, missingTranslation?: int, visible?: bool, locked?: bool} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>                                                          $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t');

        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(tt.tag)')
                ->from(TagTranslation::class, 'tt')
                ->andWhere('LOWER(tt.name) LIKE :search');
            $qb->andWhere($qb->expr()->orX('LOWER(t.tagName) LIKE :search', $qb->expr()->in('t.id', $translations->getDQL())))
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        if (isset($filters['parent'])) {
            $qb->andWhere('IDENTITY(t.parent) = :parent')->setParameter('parent', $filters['parent']);
        }
        if (isset($filters['root'])) {
            $qb->andWhere('t.parent IS NULL');
        }
        if (isset($filters['missingTranslation'])) {
            // LENGTH(): a blank name equals an empty one in some collations.
            $qb->andWhere(\sprintf('NOT EXISTS (SELECT mt.id FROM %s mt WHERE mt.tag = t AND IDENTITY(mt.translation) = :missingTranslation AND LENGTH(mt.name) > 0)', TagTranslation::class))
                ->setParameter('missingTranslation', $filters['missingTranslation']);
        }
        foreach (['visible', 'locked'] as $flag) {
            if (isset($filters[$flag])) {
                $qb->andWhere(\sprintf('t.%1$s = :%1$s', $flag))->setParameter($flag, $filters[$flag]);
            }
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('t.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('t.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Tags matching `$search` as the `search` filter of createAdminListQueryBuilder(), most
     * recently updated first.
     *
     * @return array{list<Tag>, int} a page and the total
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
        $rows = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.parent) AS parent', 'COUNT(t.id) AS children')
            ->andWhere('IDENTITY(t.parent) IN (:parents)')
            ->setParameter('parents', $parentIds)
            ->groupBy('t.parent')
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
     * @return list<Tag>
     */
    public function findChildren(array $parentIds, int $perParent): array
    {
        if ([] === $parentIds) {
            return [];
        }

        // ponytail: siblings sorted by position, the parent tag `childrenOrder` is not applied
        // (back-office ordering); rank per parent order if clients need it.
        // DQL has no window function: rank the children in SQL, then load the first ones.
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM (
                SELECT t.id, ROW_NUMBER() OVER (PARTITION BY t.parent_tag_id ORDER BY t.position, t.id) AS child_rank
                FROM tags t
                WHERE t.parent_tag_id IN (:parents)
            ) ranked WHERE child_rank <= :perParent',
            ['parents' => $parentIds, 'perParent' => $perParent],
            ['parents' => ArrayParameterType::INTEGER, 'perParent' => ParameterType::INTEGER],
        );
        if ([] === $ids) {
            return [];
        }

        /** @var list<Tag> $children */
        $children = $this->createQueryBuilder('t')
            ->addSelect('tt', 'ttt')
            ->leftJoin('t.translatedTags', 'tt')
            ->leftJoin('tt.translation', 'ttt')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', array_map(intval(...), $ids))
            ->addOrderBy('t.position', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $children;
    }
}
