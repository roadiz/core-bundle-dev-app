<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * Count and page of a listing query already filtered by the actor's rights and sorted
 * deterministically (unique tiebreaker such as the id); null when nothing can match.
 */
final class AdminListingQuery
{
    public static function count(Query|QueryBuilder|null $query): int
    {
        return null === $query ? 0 : \count(new Paginator($query, false));
    }

    /**
     * @return array{list<object>, int}
     */
    public static function page(Query|QueryBuilder|null $query, int $offset, int $limit): array
    {
        if (null === $query) {
            return [[], 0];
        }
        $paginator = new Paginator($query->setFirstResult($offset)->setMaxResults($limit), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Number of distinct items of a listing query by value of a DQL expression, the most frequent first, then by value.
     *
     * @param string                               $value       DQL expression
     * @param string                               $item        DQL path of the identifier of the item
     * @param (\Closure(QueryBuilder): Query)|null $createQuery builds the query, e.g. with hints
     *
     * @return list<array{value: mixed, count: int}>
     */
    public static function countByValue(QueryBuilder $queryBuilder, string $value, string $item, ?int $limit = null, ?\Closure $createQuery = null): array
    {
        $facetQueryBuilder = (clone $queryBuilder)
            ->select($value.' AS facetValue', 'COUNT(DISTINCT '.$item.') AS facetCount')
            ->groupBy('facetValue')
            ->orderBy('facetCount', 'DESC')
            ->addOrderBy('facetValue', 'ASC')
            ->setMaxResults($limit);
        $query = null !== $createQuery ? $createQuery($facetQueryBuilder) : $facetQueryBuilder->getQuery();
        /** @var list<array{facetValue: mixed, facetCount: int|string}> $rows */
        $rows = $query->getScalarResult();

        return array_map(fn (array $row) => ['value' => $row['facetValue'], 'count' => (int) $row['facetCount']], $rows);
    }
}
