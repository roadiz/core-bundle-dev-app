<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Admin\State\AdminSubject;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Reference\EntityReferences;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Usage groups of an entity class: the AdminUsageContributorInterface services, then one
 * ReferenceUsageContributor per declared reference to the class (EntityReferences) whose
 * referrers have a describer (AdminReferrerDescriberInterface), sorted by key.
 *
 * @internal
 */
final readonly class AdminUsageContributors
{
    /**
     * @param iterable<AdminUsageContributorInterface>  $contributors
     * @param iterable<AdminReferrerDescriberInterface> $describers
     */
    public function __construct(
        #[AutowireIterator(AdminUsageContributorInterface::class)]
        private iterable $contributors,
        #[AutowireIterator(AdminReferrerDescriberInterface::class)]
        private iterable $describers,
        private EntityReferences $references,
        private AdminReferenceRepository $referenceRepository,
        private AdminSubject $adminSubject,
    ) {
    }

    /**
     * Contributors that may support entities of the class: check supports() on each subject.
     *
     * @param class-string $class
     *
     * @return list<AdminUsageContributorInterface>
     */
    public function forClass(string $class): array
    {
        $references = [];
        foreach ($this->references->forTarget($class) as $reference) {
            foreach ($this->describers as $describer) {
                if (is_a($reference->source, $describer->getSourceClass(), true)) {
                    $references[] = new ReferenceUsageContributor($reference, $describer, $this->referenceRepository, $this->adminSubject);
                }
            }
        }
        usort($references, fn (ReferenceUsageContributor $a, ReferenceUsageContributor $b) => strcmp($a->getKey(), $b->getKey()));

        return [...iterator_to_array($this->contributors, false), ...$references];
    }
}
