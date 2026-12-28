<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An attribute (`/api/admin/attributes`), with its translations and documents; the nodes holding it are listed by
 * `/api/admin/nodes/{id}/attribute_values`.
 *
 * @internal
 */
final readonly class AdminAttribute implements AdminResourceInterface
{
    /**
     * @param list<array{locale: string, label: string|null, options: array<string|null>|null}> $translations
     * @param list<array{id: int|null, label: string|null, accessible: bool}>|null              $documents
     */
    public function __construct(
        private Attribute $attribute,
        public int $id,
        /** Unique code (slug). */
        public string $code,
        /** Label in the default translation, else the code. */
        public string $label,
        /** Locale of `label`, null when it is the code. */
        public ?string $labelLocale,
        /** Value type: 0 string, 1 date-time, 2 boolean, 3 integer, 4 decimal, 5 percent, 6 email, 7 color, 8 enum, 9 date, 10 country. */
        public int $type,
        public ?string $color,
        public bool $searchable,
        public int $weight,
        /** Attribute group id, null without group. */
        public ?int $group,
        /** Realm id of new node values, null for none. */
        public ?int $defaultRealm,
        /** Translated labels and options, default translation first. */
        public array $translations,
        /** Ordered documents (opaque when not readable); only read on the item (null in collections). */
        public ?array $documents,
    ) {
    }

    /**
     * @param AdminDocumentNormalizer|null $documents reads the documents (item only: votes cost queries)
     */
    public static function fromEntity(Attribute $attribute, ?AdminDocumentNormalizer $documents = null): self
    {
        $translations = [];
        foreach ($attribute->getAttributeTranslations() as $translation) {
            $locale = $translation->getTranslation();
            if (null !== $locale) {
                $translations[] = [[!$locale->isDefaultTranslation(), $locale->getId()], [
                    'locale' => $locale->getLocale(),
                    'label' => $translation->getLabel(),
                    'options' => $translation->getOptions(),
                ]];
            }
        }
        // Default translation first.
        usort($translations, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $group = $attribute->getGroup();
        $realm = $attribute->getDefaultRealm();

        return new self(
            $attribute,
            $attribute->getId() ?? throw new \LogicException('Only persisted attributes are exposed.'),
            $attribute->getCode(),
            self::labelOf($attribute),
            self::labelLocaleOf($attribute),
            $attribute->getType(),
            $attribute->getColor(),
            $attribute->isSearchable(),
            $attribute->getWeight(),
            $group instanceof AttributeGroup ? $group->getId() : null,
            $realm instanceof Realm ? $realm->getId() : null,
            array_column($translations, 1),
            null !== $documents ? array_values(array_map(
                fn (Document $document) => $documents->reference($document),
                $attribute->getDocuments()->toArray(),
            )) : null,
        );
    }

    /**
     * Label in the default translation, else the code.
     */
    public static function labelOf(Attribute $attribute): string
    {
        foreach ($attribute->getAttributeTranslations() as $translation) {
            if (true === $translation->getTranslation()?->isDefaultTranslation()) {
                return $attribute->getLabelOrCode($translation->getTranslation());
            }
        }

        return $attribute->getCode();
    }

    /**
     * Locale of labelOf(), null when it is the code.
     */
    public static function labelLocaleOf(Attribute $attribute): ?string
    {
        foreach ($attribute->getAttributeTranslations() as $translation) {
            if (true === $translation->getTranslation()?->isDefaultTranslation() && !empty($translation->getLabel())) {
                return $translation->getTranslation()->getLocale();
            }
        }

        return null;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Attribute
    {
        return $this->attribute;
    }
}
