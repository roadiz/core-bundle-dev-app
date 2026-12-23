<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A folder of the folder tree (`/api/admin/folders/tree`, `/api/admin/folders/{id}/tree`) with
 * its first children, down to the requested depth.
 *
 * @internal
 */
final readonly class AdminFolderTreeNode implements AdminResourceInterface
{
    /**
     * @param list<AdminFolderTreeNode>|null $children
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
        /** Number of children. */
        public int $childrenCount,
        /**
         * First children, at most `childrenPerPage`, sorted by position then id. Null when the
         * requested depth is reached.
         */
        #[ApiProperty(readableLink: true)]
        public ?array $children,
        /**
         * Next page of the children (`/api/admin/folders?parent={id}&order[position]=asc&page=&itemsPerPage=`):
         * page 1 when `children` is null, page 2 when `children` is truncated. Null when every
         * child is loaded (or there is none).
         */
        public ?string $childrenNext,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Folder
    {
        return $this->folder;
    }
}
