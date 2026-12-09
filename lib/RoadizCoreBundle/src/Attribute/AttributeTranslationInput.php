<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Model\AttributeTranslationInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Label and options of an attribute in one translation.
 */
final class AttributeTranslationInput
{
    /**
     * @param array<string|null>|null $options
     */
    public function __construct(
        #[Assert\NotNull]
        public ?TranslationInterface $translation = null,
        #[Assert\Length(max: 250)]
        public string $label = '',
        public ?array $options = [],
    ) {
    }

    public static function fromTranslation(AttributeTranslationInterface $attributeTranslation): self
    {
        return new self(
            $attributeTranslation->getTranslation(),
            $attributeTranslation->getLabel() ?? '',
            $attributeTranslation->getOptions(),
        );
    }
}
