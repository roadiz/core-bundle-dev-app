<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;

/**
 * A folder of a subtree export (`/api/admin/folders/{id}/export`): the folder item (AdminFolder),
 * its documents as document items, and its children, down to the requested depth.
 *
 * @internal
 */
final readonly class AdminFolderExport extends AdminFolder
{
    /**
     * @param list<AdminDocument>          $documents
     * @param list<AdminFolderExport>|null $children
     */
    public function __construct(
        AdminFolder $folder,
        /**
         * Readable documents filed in the folder (custom form answer attachments need
         * CustomFormAnswerVoter::READ, raw copies excluded), sorted by id.
         */
        #[ApiProperty(readableLink: true)]
        public array $documents,
        /** Children, sorted by position then id. Null when the requested depth is reached. */
        #[ApiProperty(readableLink: true)]
        public ?array $children,
    ) {
        parent::__construct(
            $folder->getEntity(),
            $folder->id,
            $folder->folderName,
            $folder->name,
            $folder->nameLocale,
            $folder->color,
            $folder->visible,
            $folder->locked,
            $folder->position,
            $folder->parent,
            $folder->translations,
            $folder->createdAt,
            $folder->updatedAt,
        );
    }
}
