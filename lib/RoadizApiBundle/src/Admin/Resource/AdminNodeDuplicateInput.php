<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `POST /api/admin/nodes/{id}/duplicate` (NodeDuplicatorService): the copy goes under `parent`, just before
 * `before` or just after `after` (children of `parent`), else last; without any of them, next to the original.
 *
 * @internal
 */
final readonly class AdminNodeDuplicateInput
{
    public function __construct(
        /** Copy parent node id, `null` for the root; absent: the parent of the original. */
        public ?int $parent = AdminNodeMoveInput::CURRENT_PARENT,
        /** Sibling node id to place the copy just before. */
        public ?int $before = null,
        /** Sibling node id to place the copy just after. */
        public ?int $after = null,
    ) {
    }
}
