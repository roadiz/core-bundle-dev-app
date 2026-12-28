<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `POST /api/admin/nodes/{id}/move` (NodeMoverService): under `parent`, just before `before` or just after
 * `after` (children of `parent`), else at `position`, else at the current position.
 *
 * @internal
 */
final readonly class AdminNodeMoveInput
{
    /** `parent` absent from the body: the node stays under its current parent (node ids start at 1). */
    public const int CURRENT_PARENT = 0;

    public function __construct(
        /** New parent node id, `null` for the root; absent: the current parent. */
        public ?int $parent = self::CURRENT_PARENT,
        public ?float $position = null,
        /** Sibling node id to move just before. */
        public ?int $before = null,
        /** Sibling node id to move just after. */
        public ?int $after = null,
    ) {
    }
}
