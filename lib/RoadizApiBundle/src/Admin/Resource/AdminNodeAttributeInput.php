<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/attribute_values` (NodeAttributeManager::add()).
 *
 * @internal
 */
final readonly class AdminNodeAttributeInput
{
    public function __construct(
        /** Attribute id. */
        #[Assert\Positive]
        public int $attribute,
    ) {
    }
}
