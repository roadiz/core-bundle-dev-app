<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tag;

use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Translated name, description and documents of a tag, in their order.
 */
final class TagTranslationInput
{
    /**
     * @param list<Document> $documents
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 250)]
        public string $name = '',
        public ?string $description = null,
        public array $documents = [],
    ) {
    }

    public static function fromTranslation(TagTranslation $translation): self
    {
        return new self($translation->getName(), $translation->getDescription(), self::documents($translation));
    }

    /**
     * @return list<Document>
     */
    public static function documents(?TagTranslation $translation): array
    {
        if (null === $translation) {
            return [];
        }

        return array_values($translation->getDocuments());
    }
}
