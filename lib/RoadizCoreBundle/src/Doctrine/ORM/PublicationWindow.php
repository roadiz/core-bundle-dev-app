<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\ORM;

use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * DQL condition keeping published content only, as NodesSources::isPublished(): the node status, and the publication
 * window (`publishedAt`, `unpublishedAt`) of its node-source.
 */
final class PublicationWindow
{
    /**
     * @param string      $nodeAlias   alias of the Node entity in the query
     * @param string|null $sourceAlias alias of the NodesSources entity in the query; without it, the node must have at
     *                                 least one published node-source, whatever its translation
     */
    public static function published(QueryBuilder $qb, string $nodeAlias, ?string $sourceAlias = null): Andx
    {
        $qb->setParameter('publication_window_status', NodeStatus::PUBLISHED)
            ->setParameter('publication_window_now', new \DateTime());
        $published = $qb->expr()->andX($qb->expr()->eq($nodeAlias.'.status', ':publication_window_status'));

        if (null !== $sourceAlias) {
            return $published->addMultiple(self::insideWindow($qb, $sourceAlias));
        }

        $alias = $nodeAlias.'_window';
        $sources = $qb->getEntityManager()->createQueryBuilder()
            ->select($alias.'.id')
            ->from(NodesSources::class, $alias)
            // By id: FilterEagerLoadingExtension renames aliases followed by a dot only.
            ->andWhere($qb->expr()->eq(sprintf('IDENTITY(%s.node)', $alias), $nodeAlias.'.id'))
            ->andWhere(...self::insideWindow($qb, $alias));

        return $published->add($qb->expr()->exists($sources->getDQL()));
    }

    /**
     * @return list<\Stringable>
     */
    private static function insideWindow(QueryBuilder $qb, string $sourceAlias): array
    {
        return [
            $qb->expr()->lte($sourceAlias.'.publishedAt', ':publication_window_now'),
            $qb->expr()->orX(
                $qb->expr()->isNull($sourceAlias.'.unpublishedAt'),
                $qb->expr()->gt($sourceAlias.'.unpublishedAt', ':publication_window_now')
            ),
        ];
    }
}
