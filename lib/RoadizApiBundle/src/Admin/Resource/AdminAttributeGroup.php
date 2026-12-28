<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An attribute group (`/api/admin/attribute_groups`); its attributes are listed by `/api/admin/attributes?group={id}`.
 *
 * @internal
 */
final readonly class AdminAttributeGroup implements AdminResourceInterface
{
    /**
     * @param list<array{locale: string, name: string}> $translations
     */
    public function __construct(
        private AttributeGroup $group,
        public int $id,
        /** Unique canonical name (slug). */
        public string $canonicalName,
        /** Name in the default translation, else the canonical name. */
        public string $name,
        /** Locale of `name`, null when it is the canonical name. */
        public ?string $nameLocale,
        /** Translated names, default translation first. */
        public array $translations,
    ) {
    }

    public static function fromEntity(AttributeGroup $group): self
    {
        $translations = [];
        foreach ($group->getAttributeGroupTranslations() as $translation) {
            $locale = $translation->getTranslation();
            if (null !== $locale) {
                $translations[] = [[!$locale->isDefaultTranslation(), $locale->getId()], ['locale' => $locale->getLocale(), 'name' => $translation->getName()]];
            }
        }
        // Default translation first.
        usort($translations, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return new self(
            $group,
            $group->getId() ?? throw new \LogicException('Only persisted attribute groups are exposed.'),
            $group->getCanonicalName() ?? '',
            self::nameOf($group),
            self::nameLocaleOf($group),
            array_column($translations, 1),
        );
    }

    /**
     * Name in the default translation, else the canonical name.
     */
    public static function nameOf(AttributeGroup $group): string
    {
        foreach ($group->getAttributeGroupTranslations() as $translation) {
            if (true === $translation->getTranslation()?->isDefaultTranslation()) {
                return $group->getTranslatedName($translation->getTranslation()) ?? '';
            }
        }

        return $group->getCanonicalName() ?? '';
    }

    /**
     * Locale of nameOf(), null when it is the canonical name.
     */
    public static function nameLocaleOf(AttributeGroup $group): ?string
    {
        foreach ($group->getAttributeGroupTranslations() as $translation) {
            if (true === $translation->getTranslation()?->isDefaultTranslation() && '' !== $translation->getName()) {
                return $translation->getTranslation()->getLocale();
            }
        }

        return null;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): AttributeGroup
    {
        return $this->group;
    }
}
