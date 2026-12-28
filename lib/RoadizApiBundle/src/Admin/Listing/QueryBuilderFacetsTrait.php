<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Facets of a listing counted from its query builder (AbstractQueryBuilderListing), hence with its rights and filters:
 * the listing implements AdminFacetedListingInterface and declares facetExpressions(). Its createQueryBuilder() is never
 * null.
 *
 * @experimental the contract may still change
 *
 * @phpstan-require-extends AbstractQueryBuilderListing
 */
trait QueryBuilderFacetsTrait
{
    /**
     * DQL path of the identifier of the listed entity, e.g. `t.id`.
     */
    abstract private function facetItem(): string;

    /**
     * Facets by name, that of the filter accepting their values: the DQL expression of the value, what turns the value
     * read from the database into the value of the filter, and the to-many association to join for it (path, alias).
     *
     * @return array<string, array{value: string, cast: \Closure(string): (string|int|bool), join?: array{string, string}}>
     */
    abstract private function facetExpressions(): array;

    /**
     * @param array<string, mixed> $query
     */
    abstract protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder;

    #[\Override]
    public function getFacets(): array
    {
        return array_keys($this->facetExpressions());
    }

    #[\Override]
    public function facets(Actor $actor, array $filters, array $names): array
    {
        $names = array_unique($names);
        $expressions = $this->facetExpressions();
        foreach ($names as $name) {
            if (!isset($expressions[$name])) {
                throw new BadRequestHttpException(\sprintf('Unknown facet "%s", see /api/admin/listings.', $name));
            }
        }

        $queryBuilder = $this->createQueryBuilder($actor, $filters);
        $facets = [];
        foreach ($names as $name) {
            $facetQueryBuilder = clone $queryBuilder;
            if (isset($expressions[$name]['join'])) {
                $facetQueryBuilder->innerJoin(...$expressions[$name]['join']);
            }
            $rows = AdminListingQuery::countByValue($facetQueryBuilder, $expressions[$name]['value'], $this->facetItem(), self::MAX_FACET_VALUES + 1, $this->createQuery(...));
            $facets[$name] = [
                'values' => array_map(fn (array $row) => [
                    'value' => null !== $row['value'] ? $expressions[$name]['cast']((string) $row['value']) : null,
                    'count' => $row['count'],
                ], \array_slice($rows, 0, self::MAX_FACET_VALUES)),
                'capped' => \count($rows) > self::MAX_FACET_VALUES,
            ];
        }

        return $facets;
    }
}
