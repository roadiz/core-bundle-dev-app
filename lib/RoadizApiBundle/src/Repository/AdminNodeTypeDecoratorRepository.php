<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;

/**
 * Node-type decorator queries of the administration API.
 *
 * @extends ServiceEntityRepository<NodeTypeDecorator>
 *
 * @internal
 */
final class AdminNodeTypeDecoratorRepository extends ServiceEntityRepository
{
    /** Sortable decorator fields. */
    public const array ORDER_FIELDS = ['id', 'path', 'property'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NodeTypeDecorator::class);
    }

    /**
     * Sorted decorator list, with a unique tiebreaker (id) for a stable pagination. NodeTypeDecoratorVoter::READ of
     * Core only needs ROLE_ACCESS_NODETYPES (required by the listing): no restriction here.
     *
     * @param array{nodeType?: string, property?: NodeTypeDecoratorProperty} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>              $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d');
        if (isset($filters['nodeType'])) {
            $qb->andWhere('d.path LIKE :nodeType')
                ->setParameter('nodeType', addcslashes($filters['nodeType'], '%_\\').'.%');
        }
        if (isset($filters['property'])) {
            $qb->andWhere('d.property = :property')->setParameter('property', $filters['property']->value);
        }
        foreach ($order as $field => $direction) {
            $qb->addOrderBy('d.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('d.id', 'ASC');
        }

        return $qb;
    }
}
