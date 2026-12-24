<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Where to put an item among its siblings: `first`, `last`, or `before` or `after` the `sibling` id. Body of
 * `POST /api/admin/{resource}/{id}/move` for an entity ordered among its siblings; the processor finds the sibling and
 * gives a PositionPlacement to the service that moves the entity.
 */
final readonly class AdminPlacementInput
{
    public function __construct(
        #[Assert\Choice([PositionPlacement::FIRST, PositionPlacement::LAST, PositionPlacement::BEFORE, PositionPlacement::AFTER])]
        public string $position,
        /** Required with `before` and `after`. */
        #[Assert\When(
            expression: 'this.position in ["before", "after"]',
            constraints: [new Assert\NotNull(message: 'A sibling is required to place before or after it.')],
        )]
        public ?int $sibling = null,
    ) {
    }
}
