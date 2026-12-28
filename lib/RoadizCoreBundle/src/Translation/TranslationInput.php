<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Translation;

use RZ\Roadiz\CoreBundle\Entity\Translation;

/**
 * The values of a translation to create or update. Whether it is the default translation is changed by
 * TranslationManager::makeDefault() only.
 */
final class TranslationInput
{
    public function __construct(
        public ?string $name = null,
        public ?string $locale = null,
        public bool $available = true,
        public ?string $overrideLocale = null,
    ) {
    }

    public static function fromTranslation(Translation $translation): self
    {
        return new self(
            $translation->getName(),
            $translation->getLocale(),
            $translation->isAvailable(),
            $translation->getOverrideLocale(),
        );
    }
}
