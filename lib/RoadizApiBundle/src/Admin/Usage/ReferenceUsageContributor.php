<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Admin\State\AdminSubject;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;

/**
 * Usage group of a declared reference (EntityReferenceProviderInterface) whose referrers have a
 * describer (AdminReferrerDescriberInterface): built by AdminUsageContributors, not a service.
 * Totals and counts are COUNT(DISTINCT item) of the restricted query, counts grouped by subject.
 *
 * @internal
 */
final readonly class ReferenceUsageContributor implements AdminUsageCounterInterface
{
    public function __construct(
        private EntityReference $reference,
        private AdminReferrerDescriberInterface $describer,
        private AdminReferenceRepository $repository,
        private AdminSubject $adminSubject,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return is_a($subject, $this->reference->target) || is_a($this->reference->target, $subject::class, true);
    }

    #[\Override]
    public function getKey(): string
    {
        return $this->describer->getKey();
    }

    #[\Override]
    public function getLabel(): string
    {
        return $this->describer->getLabel();
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        return $this->repository->findUsage($this->reference, $this->describer, $this->adminSubject->id($subject), $offset, $limit);
    }

    #[\Override]
    public function countMany(array $subjects): array
    {
        return $this->repository->countUsage($this->reference, $this->describer, array_map($this->adminSubject->id(...), $subjects));
    }
}
