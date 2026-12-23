<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/placements` (SharedBlockManager).
 *
 * @internal
 */
final readonly class AdminSharedBlockPlacementInput
{
    /**
     * @param list<string>|null $locales
     */
    public function __construct(
        /** Node id of the shared block, see `/api/admin/nodes?sharedBlock=1`. */
        public int $sharedBlock,
        /** Default: last. */
        #[Assert\Valid]
        public ?AdminPlacementInput $placement = null,
        /** Title of the placement in each translation (default: those of the shared block). */
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: 250)]
        public ?string $title = null,
        /** Locales of the placement (default: all those the parent and the shared block have in common). */
        #[Assert\Count(min: 1)]
        #[Assert\All([new Assert\Type('string')])]
        public ?array $locales = null,
        /** Node-type of the placement, only needed when several ones accept the shared block under the parent. */
        public ?string $nodeType = null,
    ) {
    }
}
