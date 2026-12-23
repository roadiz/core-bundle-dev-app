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

    /**
     * Number of distinct items of a listing query by value of a DQL expression, the most frequent first, then by value.
     *
     * @param string $value DQL expression
     * @param string $item  DQL path of the identifier of the item
     *
     * @return list<array{value: mixed, count: int}>
     */
    public static function countByValue(QueryBuilder $queryBuilder, string $value, string $item, ?int $limit = null): array
    {
        /** @var list<array{facetValue: mixed, facetCount: int|string}> $rows */
        $rows = (clone $queryBuilder)
            ->select($value.' AS facetValue', 'COUNT(DISTINCT '.$item.') AS facetCount')
            ->groupBy('facetValue')
            ->orderBy('facetCount', 'DESC')
            ->addOrderBy('facetValue', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_map(fn (array $row) => ['value' => $row['facetValue'], 'count' => (int) $row['facetCount']], $rows);
    }
}
