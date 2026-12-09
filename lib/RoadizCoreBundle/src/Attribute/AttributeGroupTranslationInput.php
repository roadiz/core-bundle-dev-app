<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Model\AttributeGroupTranslationInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Name of an attribute group in one translation.
 */
final class AttributeGroupTranslationInput
{
    public function __construct(
        #[Assert\NotNull]
        public ?TranslationInterface $translation = null,
        #[Assert\Length(max: 255)]
        public string $name = '',
    ) {
    }

    public static function fromTranslation(AttributeGroupTranslationInterface $attributeGroupTranslation): self
    {
        return new self($attributeGroupTranslation->getTranslation(), $attributeGroupTranslation->getName());
    }
}
