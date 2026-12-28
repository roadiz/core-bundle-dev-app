<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

/**
 * A usage contributor that counts many subjects at once (`/usage_counts`), e.g. with one query
 * grouped by subject. Without it, each subject is counted with getUsage($subject, 0, 0).
 *
 * The counts follow the security contract of the getUsage() totals: only readable items.
 */
interface AdminUsageCounterInterface extends AdminUsageContributorInterface
{
    /**
     * @param non-empty-list<object> $subjects supported subjects of the same class
     *
     * @return array<int|string, int> getUsage() total by subject id (AdminSubject::id()), a
     *                                missing subject counting 0
     */
    public function countMany(array $subjects): array;
}
