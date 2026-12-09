<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Canonical name and translated names of an attribute group, as AttributeManager::createGroup() and updateGroup()
 * set them.
 */
final class AttributeGroupInput
{
    /**
     * @param list<AttributeGroupTranslationInput> $translations
     */
    public function __construct(
        public string $canonicalName = '',
        #[Assert\Valid]
        public array $translations = [],
    ) {
    }

    public static function fromGroup(AttributeGroup $group): self
    {
        return new self(
            $group->getCanonicalName() ?? '',
            array_values(array_map(
                AttributeGroupTranslationInput::fromTranslation(...),
                $group->getAttributeGroupTranslations()->toArray(),
            )),
        );
    }
}
