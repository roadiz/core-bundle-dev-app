<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * Hydra pagination (`page`, bounded `itemsPerPage`) for admin providers, which do not use the
 * Doctrine provider of API Platform. The query (or array) must already be filtered by the
 * actor's rights and sorted deterministically (unique tiebreaker such as the id): the total
 * only counts authorized items.
 */
final readonly class AdminPagination
{
    public function __construct(
        private Pagination $pagination,
    ) {
    }

    /**
     * @template T of object
     *
     * @param callable(mixed): T $map maps each query result to its admin resource
     *
     * @return TraversablePaginator<T>
     */
    public function paginateQuery(Query|QueryBuilder $query, callable $map, Operation $operation, array $context): TraversablePaginator
    {
        [$page, $offset, $limit] = $this->pagination->getPagination($operation, $context);
        $paginator = new Paginator($query->setFirstResult($offset)->setMaxResults($limit), false);

        return new TraversablePaginator(
            new \ArrayIterator(array_map($map, iterator_to_array($paginator, false))),
            $page,
            $limit,
            \count($paginator),
        );
    }

    /**
     * @template S
     * @template T of object
     *
     * @param array<S>       $items all authorized items, sorted
     * @param callable(S): T $map   maps an item of the requested page to its admin resource
     *
     * @return TraversablePaginator<T>
     */
    public function paginateArray(array $items, callable $map, Operation $operation, array $context): TraversablePaginator
    {
        [$page, $offset, $limit] = $this->pagination->getPagination($operation, $context);

        return new TraversablePaginator(
            new \ArrayIterator(array_map($map, \array_slice($items, $offset, $limit))),
            $page,
            $limit,
            \count($items),
        );
    }

    /**
     * @template T of object
     *
     * @param callable(int, int): array{list<T>, int} $fetch returns the authorized items of the page
     *                                                       (offset, limit) and their total
     *
     * @return TraversablePaginator<T>
     */
    public function paginate(callable $fetch, Operation $operation, array $context): TraversablePaginator
    {
        [$page, $offset, $limit] = $this->pagination->getPagination($operation, $context);
        [$items, $total] = $fetch($offset, $limit);

        return new TraversablePaginator(new \ArrayIterator($items), $page, $limit, $total);
    }
}
