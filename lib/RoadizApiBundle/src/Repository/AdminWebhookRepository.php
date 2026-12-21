<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Webhook;

/**
 * Webhook queries of the administration API.
 *
 * @extends ServiceEntityRepository<Webhook>
 */
final class AdminWebhookRepository extends ServiceEntityRepository
{
    /** Sortable webhook fields: never the secret. */
    public const array ORDER_FIELDS = ['createdAt', 'description', 'messageType', 'lastTriggeredAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Webhook::class);
    }

    /**
     * Sorted webhook list (oldest first by default), with a unique tiebreaker (id) for a stable pagination.
     * WebhookVoter::READ of Core only needs ROLE_ACCESS_WEBHOOKS (required by the listing): no restriction here.
     *
     * @param array{search?: string}                            $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('w');
        if (isset($filters['search'])) {
            $qb->andWhere('LOWER(w.description) LIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        foreach ([] !== $order ? $order : ['createdAt' => 'ASC'] as $field => $direction) {
            $qb->addOrderBy('w.'.$field, $direction);
        }

        return $qb->addOrderBy('w.id', 'ASC');
    }
}
