<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A tag (`/api/admin/tags`); its tagged nodes are listed by `/api/admin/nodes?tags[]={id}`.
 * Not final: AdminTagExport adds its children.
 *
 * @internal
 */
readonly class AdminTag implements AdminResourceInterface
{
    /**
     * @param list<array{id: int, locale: string, name: string, description: string|null, documents: list<array{id: int|null, label: string|null, accessible: bool}>|null}> $translations
     */
    public function __construct(
        private Tag $tag,
        public int $id,
        /** Unique tag name (slug). */
        public string $tagName,
        /** Name in the default translation, else the tag name. */
        public string $name,
        /** Locale of `name`, null when it is the tag name. */
        public ?string $nameLocale,
        public string $color,
        public bool $visible,
        public bool $locked,
        /** Position among its siblings. */
        public float $position,
        /** Parent tag id, null at root. */
        public ?int $parent,
        public string $childrenOrder,
        public string $childrenOrderDirection,
        /** Translations, default first; their `documents` are only read on the item (null in collections). */
        public array $translations,
        public ?\DateTime $createdAt,
        public ?\DateTime $updatedAt,
    ) {
    }

    /**
     * @param AdminDocumentNormalizer|null $documents reads the documents of the translations (item only: votes cost queries)
     * @param list<string>|null            $locales   locales of the translations to keep, null for all of them
     */
    public static function fromEntity(Tag $tag, ?AdminDocumentNormalizer $documents = null, ?array $locales = null): self
    {
        $translations = array_filter(
            $tag->getTranslatedTags()->toArray(),
            fn (TagTranslation $translation) => null === $locales || \in_array($translation->getTranslation()->getLocale(), $locales, true),
        );
        usort($translations, fn (TagTranslation $a, TagTranslation $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);
        $parent = $tag->getParent();

        return new self(
            $tag,
            $tag->getId() ?? throw new \LogicException('Only persisted tags are exposed.'),
            $tag->getTagName(),
            self::nameOf($tag),
            self::nameLocaleOf($tag),
            $tag->getColor(),
            $tag->isVisible(),
            $tag->isLocked(),
            $tag->getPosition(),
            $parent instanceof Tag ? $parent->getId() : null,
            $tag->getChildrenOrder(),
            $tag->getChildrenOrderDirection(),
            array_map(fn (TagTranslation $translation) => [
                'id' => (int) $translation->getId(),
                'locale' => $translation->getTranslation()->getLocale(),
                'name' => $translation->getName(),
                'description' => $translation->getDescription(),
                'documents' => null !== $documents ? array_values(array_map(
                    fn (TagTranslationDocuments $usage) => $documents->reference($usage->getDocument(), $translation->getTranslation()->getLocale()),
                    $translation->getTagTranslationDocuments()->toArray(),
                )) : null,
            ], $translations),
            $tag->getCreatedAt(),
            $tag->getUpdatedAt(),
        );
    }

    /**
     * Tag name in the default translation, else its tag name.
     */
    public static function nameOf(Tag $tag): string
    {
        $name = $tag->getTranslatedTagsByDefaultTranslation()?->getName();

        return null !== $name && '' !== $name ? $name : $tag->getTagName();
    }

    /**
     * Locale of nameOf(), null when it is the tag name.
     */
    public static function nameLocaleOf(Tag $tag): ?string
    {
        $translation = $tag->getTranslatedTagsByDefaultTranslation();

        return !\in_array($translation?->getName(), [null, ''], true) ? $translation->getTranslation()->getLocale() : null;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Tag
    {
        return $this->tag;
    }
}
