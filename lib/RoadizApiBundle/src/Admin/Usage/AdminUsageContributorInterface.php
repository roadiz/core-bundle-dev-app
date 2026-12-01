<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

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
interface AdminUsageContributorInterface
{
    /**
     * Whether the subject has this group (its type, not the actor's rights).
     */
    public function supports(object $subject): bool;

    /**
     * Group key, unique among the groups of a subject (`?group=` value).
     */
    public function getKey(): string;

    public function getLabel(): string;

    /**
     * One page of the readable items, and the total of the readable items. The items are sorted
     * deterministically; large groups are counted and sliced in the query.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function getUsage(object $subject, int $offset, int $limit): array;
}
