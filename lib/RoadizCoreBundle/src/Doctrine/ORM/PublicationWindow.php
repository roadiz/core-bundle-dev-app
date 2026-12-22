<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\ORM;

use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * DQL condition keeping published nodes only: the node status, and at least one node-source whose publication date is
 * reached or missing, whatever its translation.
 *
 * @internal
 */
final class PublicationWindow
{
    /**
     * @param string $nodeAlias alias of the Node entity in the query
     */
    public static function published(QueryBuilder $qb, string $nodeAlias): Andx
    {
        $qb->setParameter('publication_window_status', NodeStatus::PUBLISHED)
            ->setParameter('publication_window_now', new \DateTime());
        $alias = $nodeAlias.'_window';
        $sources = $qb->getEntityManager()->createQueryBuilder()
            ->select($alias.'.id')
            ->from(NodesSources::class, $alias)
            // By id: FilterEagerLoadingExtension renames aliases followed by a dot only.
            ->andWhere($qb->expr()->eq(sprintf('IDENTITY(%s.node)', $alias), $nodeAlias.'.id'))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull($alias.'.publishedAt'),
                $qb->expr()->lte($alias.'.publishedAt', ':publication_window_now'),
            ));

        return $qb->expr()->andX(
            $qb->expr()->eq($nodeAlias.'.status', ':publication_window_status'),
            $qb->expr()->exists($sources->getDQL()),
        );
    }
}
