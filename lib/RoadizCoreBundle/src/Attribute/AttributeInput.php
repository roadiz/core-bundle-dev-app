<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Attribute;

use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Values of an attribute, its translations and its documents (in their order), as AttributeManager::create() and
 * update() set them.
 */
final class AttributeInput
{
    public const array TYPES = [
        AttributeInterface::STRING_T,
        AttributeInterface::DATETIME_T,
        AttributeInterface::BOOLEAN_T,
        AttributeInterface::INTEGER_T,
        AttributeInterface::DECIMAL_T,
        AttributeInterface::PERCENT_T,
        AttributeInterface::EMAIL_T,
        AttributeInterface::COLOUR_T,
        AttributeInterface::ENUM_T,
        AttributeInterface::DATE_T,
        AttributeInterface::COUNTRY_T,
    ];

    /**
     * @param list<AttributeTranslationInput> $translations
     * @param list<Document>                  $documents
     */
    public function __construct(
        public string $code = '',
        public ?AttributeGroup $group = null,
        /** Hexadecimal, checked by AttributeManager when it changes only. */
        public ?string $color = null,
        #[Assert\Choice(choices: self::TYPES)]
        public int $type = AttributeInterface::STRING_T,
        public bool $searchable = false,
        public ?int $weight = 0,
        public ?RealmInterface $defaultRealm = null,
        #[Assert\Valid]
        public array $translations = [],
        public array $documents = [],
    ) {
    }

    public static function fromAttribute(Attribute $attribute): self
    {
        $group = $attribute->getGroup();

        return new self(
            $attribute->getCode(),
            $group instanceof AttributeGroup ? $group : null,
            $attribute->getColor(),
            $attribute->getType(),
            $attribute->isSearchable(),
            $attribute->getWeight(),
            $attribute->getDefaultRealm(),
            array_values(array_map(
                AttributeTranslationInput::fromTranslation(...),
                $attribute->getAttributeTranslations()->toArray(),
            )),
            array_values($attribute->getDocuments()->toArray()),
        );
    }
}
