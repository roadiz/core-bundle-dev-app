<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Optional base of a listing counted and paged from one query builder (AdminListingQuery). The main collection of its
 * resource class, unless it overrides getOperation().
 *
 * @experimental the contract may still change
 */
abstract readonly class AbstractQueryBuilderListing implements AdminListingInterface
{
    /**
     * Items the actor may read (chroot included, see the security contract of AdminListingInterface) and matching the
     * filters, sorted deterministically; null when nothing can match.
     *
     * @param array<string, mixed> $query query parameters
     */
    abstract protected function createQueryBuilder(Actor $actor, array $query): ?QueryBuilder;

    /**
     * The query of the page, of the count and of the facets (QueryBuilderFacetsTrait). Override it to set query hints,
     * e.g. the Gedmo TranslationWalker.
     */
    protected function createQuery(QueryBuilder $queryBuilder): Query
    {
        return $queryBuilder->getQuery();
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->buildQuery($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->buildQuery($actor, $filters), $offset, $limit);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildQuery(Actor $actor, array $filters): ?Query
    {
        $queryBuilder = $this->createQueryBuilder($actor, $filters);

        return null !== $queryBuilder ? $this->createQuery($queryBuilder) : null;
    }
}
