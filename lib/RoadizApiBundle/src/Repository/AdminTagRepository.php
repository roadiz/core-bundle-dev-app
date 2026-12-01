<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;

/**
 * Tag queries of the administration API.
 *
 * @extends ServiceEntityRepository<Tag>
 */
final class AdminTagRepository extends ServiceEntityRepository
{
    /** Sortable tag fields. */
    public const array ORDER_FIELDS = ['id', 'tagName', 'position', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tag::class);
    }

    /**
     * Sorted tag list, with a unique tiebreaker (id) for a stable pagination. TagVoter::READ of
     * Core only needs ROLE_ACCESS_TAGS (required by the operation): no restriction here.
     *
     * @param array{search?: string, parent?: int}              $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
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

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('t.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('t.id', 'ASC');
        }

        return $qb;
    }
}
