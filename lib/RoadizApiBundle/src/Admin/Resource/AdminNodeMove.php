<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Response of `POST /api/admin/nodes/{id}/move`: the moved node and the redirections from its former paths.
 *
 * @internal
 */
final readonly class AdminNodeMove
{
    /**
     * @param list<array{id: int|null, query: string, type: int, nodeSourceId: int|null}> $redirections
     */
    public function __construct(
        /** The node, as `/api/admin/nodes/{id}`. */
        #[ApiProperty(readableLink: true)]
        public AdminNode $node,
        /**
         * Redirections from the former node-source paths, created or updated by the move (only in `prod`, for a
         * published and reachable node), as `{id, query, type, nodeSourceId}`.
         */
        public array $redirections,
    ) {
    }
}
