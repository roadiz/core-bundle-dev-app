<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<NodesTags>
 */
class NodesTagsRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, NodesTags::class, $dispatcher);
    }

    /**
     * @param list<Tag> $tags
     *
     * @return int the number of distinct nodes linked to any of $tags
     */
    public function countNodesTaggedWith(array $tags): int
    {
        if ([] === $tags) {
            return 0;
        }

        return (int) $this->createQueryBuilder('nt')
            ->select('COUNT(DISTINCT IDENTITY(nt.node))')
            ->andWhere('nt.tag IN (:tags)')
            ->setParameter('tags', $tags)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
