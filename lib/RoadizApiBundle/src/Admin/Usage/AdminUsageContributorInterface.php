<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Admin\State\AdminGroupContributorInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One group of the usage of an entity (`GET /api/admin/{resource}/{id}/usage`, served by
 * AdminUsageProvider), e.g. the node-sources holding a document.
 *
 * Security contract: the provider has already voted on the subject; the contributor returns and
 * counts only the items the current actor may read (filtered in the query, or by a voter on
 * small groups). An unreadable item is neither returned nor counted: a total never reveals a
 * hidden item. A role required by the whole group is checked here too: without it, the group is
 * empty (no item, total 0).
 */
#[AutoconfigureTag]
interface AdminUsageContributorInterface extends AdminGroupContributorInterface
{
    /**
     * Whether the subject has this group (its type, not the actor's rights).
     */
    public function supports(object $subject): bool;

    /**
     * One page of the readable items, and the total of the readable items. The items are sorted
     * deterministically; large groups are counted and sliced in the query.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function getUsage(object $subject, int $offset, int $limit): array;
}
