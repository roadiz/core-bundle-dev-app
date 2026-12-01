<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Tag;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A tag (`/api/admin/tags`); its tagged nodes are listed by `/api/admin/nodes?tags[]={id}`.
 */
final readonly class AdminTag implements AdminResourceInterface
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
     * Tag name in the default translation, else its tag name.
     */
    public static function nameOf(Tag $tag): string
    {
        $name = $tag->getTranslatedTagsByDefaultTranslation()?->getName();

        return null !== $name && '' !== $name ? $name : $tag->getTagName();
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Tag
    {
        return $this->tag;
    }
}
