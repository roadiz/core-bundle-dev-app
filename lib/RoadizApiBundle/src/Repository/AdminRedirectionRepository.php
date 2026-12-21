<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Redirection;

/**
 * Redirection queries of the administration API.
 *
 * @extends ServiceEntityRepository<Redirection>
 */
final class AdminRedirectionRepository extends ServiceEntityRepository
{
    /** Sortable redirection fields. */
    public const array ORDER_FIELDS = ['id', 'query', 'type', 'useCount', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Redirection::class);
    }

    /**
     * Sorted redirection list, with a unique tiebreaker (id) for a stable pagination, target node-sources fetched.
     * RedirectionVoter::READ of Core only needs ROLE_ACCESS_REDIRECTIONS (required by the listing): no restriction here.
     *
     * @param array{search?: string, node?: int, type?: int}    $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('r')
            ->addSelect('ns', 'n', 't')
            ->leftJoin('r.redirectNodeSource', 'ns')
            ->leftJoin('ns.node', 'n')
            ->leftJoin('ns.translation', 't');

        if (isset($filters['search'])) {
            $qb->andWhere($qb->expr()->orX('LOWER(r.query) LIKE :search', 'LOWER(r.redirectUri) LIKE :search'))
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        if (isset($filters['node'])) {
            $qb->andWhere('IDENTITY(ns.node) = :node')->setParameter('node', $filters['node']);
        }
        if (isset($filters['type'])) {
            $qb->andWhere('r.type = :type')->setParameter('type', $filters['type']);
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('r.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('r.id', 'ASC');
        }

        return $qb;
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<Redirection> the redirections of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }
}
