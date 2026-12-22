<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A translation (site language), available or not (`/api/admin/translations`).
 *
 * @internal
 */
final readonly class AdminTranslation implements AdminResourceInterface
{
    public function __construct(
        private Translation $translation,
        public int $id,
        /** Locale code, e.g. `fr`, used in content URLs and as `locale` parameter. */
        public string $locale,
        public string $name,
        /** Whether this is the default translation (universal fields are edited in it). */
        public bool $defaultTranslation,
        /** Whether this translation is published on the website. */
        public bool $available,
        /** Locale used in public URLs instead of `locale`, if any. */
        public ?string $overrideLocale,
    ) {
    }

    public static function fromEntity(Translation $translation): self
    {
        return new self(
            $translation,
            $translation->getId() ?? throw new \LogicException('Only persisted translations are exposed.'),
            $translation->getLocale(),
            $translation->getName(),
            $translation->isDefaultTranslation(),
            $translation->isAvailable(),
            $translation->getOverrideLocale(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Translation
    {
        return $this->translation;
    }
}
