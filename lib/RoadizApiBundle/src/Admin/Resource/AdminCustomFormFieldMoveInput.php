<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/custom_form_fields/{id}/move` (CustomFormManager::moveField): `first`, `last`, or `before`
 * or `after` the `sibling` field id, and optionally into the `groupName` group.
 *
 * @internal
 */
final readonly class AdminCustomFormFieldMoveInput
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
        /** New group of the field, `""` for none; null keeps its group. */
        public ?string $groupName = null,
    ) {
    }
}
