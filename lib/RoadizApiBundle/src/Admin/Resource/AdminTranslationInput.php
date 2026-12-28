<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/translations` (TranslationManager::create, which validates the values).
 *
 * @internal
 */
final class AdminTranslationInput
{
    public function __construct(
        /** Unique name. */
        public string $name = '',
        /** Locale code, one of the locales of the back-office form; unique. */
        public string $locale = '',
        /** Whether the translation is published on the website. */
        public bool $available = true,
        /** Locale used in public URLs instead of `locale`; unique. */
        public ?string $overrideLocale = null,
    ) {
    }

    /**
     * The translation to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Translation
    {
        return (new Translation())->setName($this->name)->setLocale($this->locale);
    }
}
