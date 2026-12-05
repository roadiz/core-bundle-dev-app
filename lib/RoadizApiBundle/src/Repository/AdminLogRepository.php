<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;

/**
 * Log queries of the administration API.
 *
 * @extends ServiceEntityRepository<Log>
 */
final class AdminLogRepository extends ServiceEntityRepository
{
    /**
     * Prefix of the Doctrine proxy class names, stored as `entity_class` by the log handler when
     * the logged entity is a proxy.
     */
    public const string PROXY_PREFIX = 'Proxies\\__CG__\\';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Log::class);
    }

    /**
     * Logs of these entities, newest first with the id as tiebreaker for a stable pagination.
     * Each class also matches its Doctrine proxy class name. Ids are compared as strings
     * (`entity_id` column) to use the `entity_class, entity_id, datetime` index.
     *
     * @param array<string, list<string>> $entities ids by entity class
     */
    public function createEntityLogsQueryBuilder(array $entities): QueryBuilder
    {
        $qb = $this->createQueryBuilder('l');
        $criteria = $qb->expr()->orX();
        foreach (array_filter($entities) as $class => $ids) {
            $i = $criteria->count();
            $criteria->add(\sprintf('l.entityClass IN (:classes%1$d) AND l.entityId IN (:ids%1$d)', $i));
            $qb->setParameter('classes'.$i, [$class, self::PROXY_PREFIX.$class], ArrayParameterType::STRING)
                ->setParameter('ids'.$i, $ids, ArrayParameterType::STRING);
        }

        // No entity, no log (an empty IN () would be invalid SQL).
        return $qb->andWhere(0 < $criteria->count() ? $criteria : '1 = 0')
            ->addOrderBy('l.datetime', 'DESC')
            ->addOrderBy('l.id', 'DESC');
    }
}
