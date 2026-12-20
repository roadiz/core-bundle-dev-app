<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Lists the referrers of one entity class in the usage groups (`/usage`, `/usage_counts`) of
 * the entities they reference (EntityReferenceProviderInterface): each declared reference whose
 * referrer is a `getSourceClass()` becomes a group (ReferenceUsageContributor). A reference
 * without describer has no group.
 *
 * The queries handed over select the referrers of the subject(s), aliased `$alias`, joined to the
 * subjects as `{$alias}_target`. Name your own joins `{$alias}_…`.
 *
 * Security contract (as AdminUsageContributorInterface): restrict() keeps only the items the
 * current actor may read, in the query, so that totals and counts never reveal a hidden item.
 *
 * @experimental
 */
#[AutoconfigureTag]
interface AdminReferrerDescriberInterface
{
    /**
     * Referrer entity class, as declared in EntityReferenceProviderInterface (subclasses match).
     *
     * @return class-string
     */
    public function getSourceClass(): string;

    /**
     * Group key, unique among the groups of the referenced entity.
     */
    public function getKey(): string;

    public function getLabel(): string;

    /**
     * Restricts the referrers to the readable items: add joins and conditions, never a select nor
     * a sort (the query is also counted and grouped by subject). Use
     * AdminReferenceRepository::restrictToGranted() for items readable through a voter.
     *
     * @return string|null DQL of the item id (each item is counted once: `$alias.id` for one item
     *                     per referrer, the id of a joined entity for one item per entity), null
     *                     when the actor may read none (empty group, total 0)
     */
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string;

    /**
     * One page of the items of the restricted query, sorted deterministically: select, sort,
     * slice and map them.
     *
     * @param string $item DQL of the item id, as returned by restrict()
     *
     * @return list<array<string, mixed>>
     */
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array;
}
