<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\ListManager;

use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;

/**
 * Perform basic filtering and search over entity listings.
 *
 * @extends EntityListManager<Tag>
 *
 * @deprecated since 2.8, will be removed in 3.0, unused: use EntityListManagerFactoryInterface instead
 */
#[Exclude]
class TagListManager extends EntityListManager
{
    public function __construct(
        ?Request $request,
        ObjectManager $entityManager,
        array $preFilters = [],
        array $preOrdering = [],
    ) {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Class "%s" is deprecated, use "%s" instead.', self::class, EntityListManagerFactoryInterface::class);
        parent::__construct($request, $entityManager, Tag::class, $preFilters, $preOrdering);
    }

    /**
     * @return array<TagTranslation>|array<Tag>
     */
    #[\Override]
    public function getEntities(): array
    {
        try {
            if ('' != $this->searchPattern) {
                return $this->entityManager
                    ->getRepository(TagTranslation::class)
                    ->searchBy($this->searchPattern, $this->filteringArray, $this->orderingArray);
            }

            return $this->paginator?->findByAtPage($this->filteringArray, $this->getPage()) ?? [];
        } catch (\Exception) {
            return [];
        }
    }
}
