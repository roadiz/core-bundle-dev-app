<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroupTranslation;
use RZ\Roadiz\CoreBundle\Entity\AttributeTranslation;

/**
 * Attribute and attribute group queries of the administration API. AttributeVoter::READ of Core only needs
 * ROLE_ACCESS_ATTRIBUTES (required by the operations): no restriction here.
 *
 * @extends ServiceEntityRepository<Attribute>
 */
final class AdminAttributeRepository extends ServiceEntityRepository
{
    /** Sortable attribute fields. */
    public const array ORDER_FIELDS = ['id', 'code', 'type', 'weight'];
    /** Sortable attribute group fields. */
    public const array GROUP_ORDER_FIELDS = ['id', 'canonicalName'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Attribute::class);
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<Attribute> the attributes of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }

    /**
     * Sorted attribute list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array{search?: string, group?: int}               $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a');
        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(at.attribute)')
                ->from(AttributeTranslation::class, 'at')
                ->andWhere('LOWER(at.label) LIKE :search');
            $qb->andWhere($qb->expr()->orX('LOWER(a.code) LIKE :search', $qb->expr()->in('a.id', $translations->getDQL())))
                ->setParameter('search', self::like($filters['search']));
        }
        if (isset($filters['group'])) {
            $qb->andWhere('IDENTITY(a.group) = :group')->setParameter('group', $filters['group']);
        }

        return self::sort($qb, 'a', $order);
    }

    /**
     * Sorted attribute group list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array{search?: string}                                  $filters
     * @param array<value-of<self::GROUP_ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminGroupListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()->select('g')->from(AttributeGroup::class, 'g');
        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(gt.attributeGroup)')
                ->from(AttributeGroupTranslation::class, 'gt')
                ->andWhere('LOWER(gt.name) LIKE :search');
            $qb->andWhere($qb->expr()->orX('LOWER(g.canonicalName) LIKE :search', $qb->expr()->in('g.id', $translations->getDQL())))
                ->setParameter('search', self::like($filters['search']));
        }

        return self::sort($qb, 'g', $order);
    }

    private static function like(string $search): string
    {
        return '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
    }

    /**
     * @param array<string, 'ASC'|'DESC'> $order
     */
    private static function sort(QueryBuilder $qb, string $alias, array $order): QueryBuilder
    {
        foreach ($order as $field => $direction) {
            $qb->addOrderBy($alias.'.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy($alias.'.id', 'ASC');
        }

        return $qb;
    }
}
