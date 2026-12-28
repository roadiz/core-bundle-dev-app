<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * An editorial report (`GET /api/admin/reports/{key}`, served by AdminReportProvider), e.g. the
 * nodes missing a translation. Listed by `GET /api/admin/reports` when isGranted().
 *
 * Security contract: the report returns and counts only the items the given actor may read,
 * filtered in the query: an unreadable item is neither returned nor counted, a total never
 * reveals a hidden item. isGranted() checks the roles the whole report needs: without them, the
 * report is left out of the list and running it is a 403.
 */
#[AutoconfigureTag]
interface AdminReportInterface
{
    /**
     * Report key (`/api/admin/reports/{key}`), unique among the reports.
     */
    public function getKey(): string;

    public function getLabel(): string;

    /**
     * What the report lists and how its items are sorted.
     */
    public function getDescription(): string;

    /**
     * Query parameters the report accepts. Pagination (`page`, `itemsPerPage`) is implied.
     *
     * @return list<array{name: string, required: bool, description: string}>
     */
    public function getParameters(): array;

    /**
     * Whether the actor may run the report (roles, not per-item rights). Votes go through
     * ActorAuthorizationChecker: a report never reads the security token of the request.
     */
    public function isGranted(Actor $actor): bool;

    /**
     * One page of the items the actor may read, and their total. The items are sorted deterministically
     * and counted and sliced in the query. With a `$limit` of 0, only the total is computed (no item
     * fetched): `GET /api/admin/reports?counts=true` counts every report so. An invalid parameter is
     * a 400 (BadRequestHttpException, see AdminQueryFilters).
     *
     * @param array<string, mixed> $filters query parameters
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function run(Actor $actor, array $filters, int $offset, int $limit): array;
}
