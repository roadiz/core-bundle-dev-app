<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilter;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Registers a report whose rows each describe one entity as an admin listing variant
 * (resource class, report key): the report implements AdminReportInterface and
 * AdminListingInterface, its static getOperation() returning its key.
 *
 * @experimental the contract may still change
 */
trait AdminReportListingTrait
{
    #[\Override]
    public function getKey(): string
    {
        return (string) static::getOperation();
    }

    /**
     * @return list<AdminListingFilter>
     */
    #[\Override]
    public function getFilters(): array
    {
        return array_map(fn (array $parameter) => new AdminListingFilter(
            rtrim($parameter['name'], '[]'),
            str_ends_with($parameter['name'], '[]') ? 'strings' : 'string',
            $parameter['description'],
            $parameter['required'],
        ), $this->getParameters());
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return $this->run($actor, $filters, 0, 0)[1];
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return $this->run($actor, $filters, $offset, $limit);
    }
}
