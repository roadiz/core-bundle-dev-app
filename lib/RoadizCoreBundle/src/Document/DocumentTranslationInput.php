<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Translated metadata of a document.
 */
final class DocumentTranslationInput
{
    public function __construct(
        #[Assert\Length(max: 250)]
        public ?string $name = null,
        public ?string $description = null,
        public ?string $copyright = null,
        public ?string $externalUrl = null,
    ) {
    }

    public static function fromTranslation(?DocumentTranslation $translation): self
    {
        return new self(
            $translation?->getName(),
            $translation?->getDescription(),
            $translation?->getCopyright(),
            $translation?->getExternalUrl(),
        );
    }
}
