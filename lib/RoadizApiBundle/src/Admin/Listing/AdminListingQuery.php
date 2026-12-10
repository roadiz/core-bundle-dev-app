<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * Count and page of a listing query already filtered by the actor's rights and sorted
 * deterministically (unique tiebreaker such as the id); null when nothing can match.
 */
final class AdminListingQuery
{
    public static function count(?QueryBuilder $queryBuilder): int
    {
        return null === $queryBuilder ? 0 : \count(new Paginator($queryBuilder->getQuery(), false));
    }

    /**
     * @return array{list<object>, int}
     */
    public static function page(?QueryBuilder $queryBuilder, int $offset, int $limit): array
    {
        if (null === $queryBuilder) {
            return [[], 0];
        }
        $paginator = new Paginator($queryBuilder->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }
}
