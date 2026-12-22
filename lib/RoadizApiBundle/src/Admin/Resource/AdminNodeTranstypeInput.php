<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/transtype` (NodeTranstyperService).
 *
 * @internal
 */
final readonly class AdminNodeTranstypeInput
{
    public function __construct(
        /** New node-type name, see `/api/admin/node_types`. */
        #[Assert\NotBlank]
        public string $nodeType,
    ) {
    }
}
