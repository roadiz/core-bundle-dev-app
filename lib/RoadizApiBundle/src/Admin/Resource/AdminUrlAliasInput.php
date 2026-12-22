<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `POST /api/admin/nodes/{id}/sources/{locale}/url_aliases`, and merge-patch of `PATCH …/url_aliases/{aliasId}`
 * (NodeSeoManager, which slugifies and validates the alias as the back-office form does).
 *
 * @internal
 */
final class AdminUrlAliasInput
{
    public function __construct(
        /** Alias, stored as a slug: not blank, at most 250 characters, used by no other alias nor node name. */
        public string $alias = '',
    ) {
    }
}
