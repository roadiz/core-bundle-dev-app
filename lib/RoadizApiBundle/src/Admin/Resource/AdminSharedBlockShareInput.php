<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/share` (SharedBlockManager).
 *
 * @internal
 */
final readonly class AdminSharedBlockShareInput
{
    public function __construct(
        /** New title of the shared block, in the default translation if it has it; the placement keeps the former one. */
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: 250)]
        public ?string $title = null,
        /** Node id of the container, only needed when the user may create under several ones. */
        public ?int $container = null,
        /** Node-type of the placement, only needed when several ones accept the block under its parent. */
        public ?string $nodeType = null,
    ) {
    }
}
