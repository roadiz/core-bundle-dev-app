<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Realm;

/**
 * Realm queries of the administration API.
 *
 * @extends ServiceEntityRepository<Realm>
 *
 * @internal
 */
final class AdminRealmRepository extends ServiceEntityRepository
{
    /** Sortable realm fields. */
    public const array ORDER_FIELDS = ['id', 'name', 'type', 'behaviour'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Realm::class);
    }

    /**
     * Sorted realm list, with a unique tiebreaker (id) for a stable pagination. RealmManagementVoter::READ of Core
     * only needs ROLE_ACCESS_REALMS (required by the listing): no restriction here.
     *
     * @param array{search?: string, type?: string, behaviour?: string} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>         $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('r');
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(r.name) LIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        foreach (['type', 'behaviour'] as $field) {
            if (isset($filters[$field])) {
                $qb->andWhere(\sprintf('r.%s = :%s', $field, $field))->setParameter($field, $filters[$field]);
            }
        }
        foreach ($order as $field => $direction) {
            $qb->addOrderBy('r.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('r.id', 'ASC');
        }

        return $qb;
    }
}
