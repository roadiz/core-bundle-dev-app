<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Admin\State\AdminGroupContributorInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One group of the administration search (`GET /api/admin/search`, served by
 * AdminSearchProvider), e.g. the node-sources containing the searched text.
 *
 * Security contract: the contributor returns and counts only the items the current actor may
 * read (filtered in the query): an unreadable item is neither returned nor counted, a total
 * never reveals a hidden item, and a field the actor may not view is never searched. A role
 * required by the whole group is checked here too: without it, the group is empty (no item,
 * total 0).
 */
#[AutoconfigureTag]
interface AdminSearchContributorInterface extends AdminGroupContributorInterface
{
    /**
     * One page of the readable matching items, and their total. The items are sorted
     * deterministically; matches are counted and sliced in the query. Filters of the query that
     * do not apply to the group (e.g. node filters for documents) are ignored.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function search(AdminSearchQuery $query, int $offset, int $limit): array;
}
