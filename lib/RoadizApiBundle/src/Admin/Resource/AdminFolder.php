<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A document folder (`/api/admin/folders`).
 */
final readonly class AdminFolder implements AdminResourceInterface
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

    public static function fromEntity(Folder $folder): self
    {
        $translations = $folder->getTranslatedFolders()->toArray();
        usort($translations, fn (FolderTranslation $a, FolderTranslation $b) => [!$a->getTranslation()->isDefaultTranslation(), $a->getTranslation()->getId()]
            <=> [!$b->getTranslation()->isDefaultTranslation(), $b->getTranslation()->getId()]);

        return new self(
            $folder,
            $folder->getId() ?? throw new \LogicException('Only persisted folders are exposed.'),
            $folder->getFolderName(),
            self::nameOf($folder),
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

    #[\Override]
    #[Ignore]
    public function getEntity(): Folder
    {
        return $this->folder;
    }
}
