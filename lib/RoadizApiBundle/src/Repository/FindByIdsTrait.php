<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

/**
 * Selection of entities by integer id (a bulk action), for a ServiceEntityRepository. Neither a filter nor a vote:
 * the caller checks what the actor may read.
 *
 * @template T of object
 *
 * @internal
 */
trait FindByIdsTrait
{
    /**
     * @param list<int|string> $ids
     *
     * @return list<T> the entities of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }
}
