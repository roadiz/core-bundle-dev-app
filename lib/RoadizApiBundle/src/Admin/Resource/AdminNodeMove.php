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
     * @param list<array{id: int|null, query: string, type: int, nodeSourceId: int|null}>                                                                                                                                                                                           $redirections
     * @param array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int, redirections: list<array{action: string, id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>} $addressEffects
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
        /**
         * Addresses and redirections changed: `addresses` as `{node, nodeSource, locale, before, after}` (descendants
         * included, the first 100, `total` counts them all) and `redirections`, those `created`, `retargeted` or `removed`
         * (`action`) as `{action, id, query, type, nodeSource, previousNodeSource}`.
         */
        public array $addressEffects,
    ) {
    }
}
