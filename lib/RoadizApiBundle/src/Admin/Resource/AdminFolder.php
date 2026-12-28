<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A document folder (`/api/admin/folders`).
 * Not final: AdminFolderExport adds its documents and children.
 *
 * @internal
 */
readonly class AdminFolder implements AdminResourceInterface
{
    /**
     * @param list<array{locale: string, name: string}> $translations
     */
    public function __construct(
        private Folder $folder,
        public int $id,
        /** Unique folder name (slug). */
        public string $folderName,
        /** Name in the default translation, else the folder name. */
        public string $name,
        /** Locale of `name`, null when it is the folder name. */
        public ?string $nameLocale,
        public string $color,
        public bool $visible,
        public bool $locked,
        /** Position among its siblings. */
        public float $position,
        /** Parent folder id, null at root. */
        public ?int $parent,
        /** Translated names, default translation first. */
        public array $translations,
        public ?\DateTime $createdAt,
        public ?\DateTime $updatedAt,
    ) {
    }

    /**
     * @param list<string>|null $locales locales of the translations to keep, null for all of them
     */
    public static function fromEntity(Folder $folder, ?array $locales = null): self
    {
        $translations = array_filter(
            $folder->getTranslatedFolders()->toArray(),
            fn (FolderTranslation $translation) => null === $locales || \in_array($translation->getTranslation()->getLocale(), $locales, true),
        );
        usort($translations, fn (FolderTranslation $a, FolderTranslation $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);

        return new self(
            $folder,
            $folder->getId() ?? throw new \LogicException('Only persisted folders are exposed.'),
            $folder->getFolderName(),
            self::nameOf($folder),
            self::nameLocaleOf($folder),
            $folder->getColor(),
            $folder->isVisible(),
            $folder->isLocked(),
            $folder->getPosition(),
            $folder->getParent() instanceof Folder ? $folder->getParent()->getId() : null,
            array_map(fn (FolderTranslation $translation) => [
                'locale' => $translation->getTranslation()->getLocale(),
                'name' => $translation->getName(),
            ], $translations),
            $folder->getCreatedAt(),
            $folder->getUpdatedAt(),
        );
    }

    /**
     * Folder name in the default translation, else its folder name.
     */
    public static function nameOf(Folder $folder): string
    {
        $name = $folder->getTranslatedFoldersByDefaultTranslation()?->getName();

        return null !== $name && '' !== $name ? $name : $folder->getFolderName();
    }

    /**
     * Locale of nameOf(), null when it is the folder name.
     */
    public static function nameLocaleOf(Folder $folder): ?string
    {
        $translation = $folder->getTranslatedFoldersByDefaultTranslation();

        return !\in_array($translation?->getName(), [null, ''], true) ? $translation->getTranslation()->getLocale() : null;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Folder
    {
        return $this->folder;
    }
}
