<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `POST /api/admin/folders/{id}/move` (FolderManager::move): under `parent`, just before `before` or just
 * after `after` (children of `parent`), else at `position`, else at the current position.
 *
 * @internal
 */
final readonly class AdminFolderMoveInput
{
    /** `parent` absent from the body: the folder stays under its current parent (folder ids start at 1). */
    public const int CURRENT_PARENT = 0;

    public function __construct(
        /** New parent folder id, `null` for the root; absent: the current parent. */
        public ?int $parent = self::CURRENT_PARENT,
        public ?float $position = null,
        /** Sibling folder id to move just before. */
        public ?int $before = null,
        /** Sibling folder id to move just after. */
        public ?int $after = null,
    ) {
    }
}
