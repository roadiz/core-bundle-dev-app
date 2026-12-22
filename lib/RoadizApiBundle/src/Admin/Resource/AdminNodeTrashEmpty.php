<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Response of `POST /api/admin/nodes/trash/empty`.
 *
 * @internal
 */
final readonly class AdminNodeTrashEmpty
{
    public function __construct(
        /** Number of deleted root nodes removed for good, each with its descendants. */
        public int $removed,
    ) {
    }
}
