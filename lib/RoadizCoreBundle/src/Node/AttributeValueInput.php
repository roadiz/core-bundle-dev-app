<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Model\RealmInterface;

/**
 * The value of a node attribute in one translation, and the realm of the attribute value (shared by all
 * translations).
 */
final readonly class AttributeValueInput
{
    public function __construct(
        public bool|\DateTimeInterface|float|int|string|null $value = null,
        public ?RealmInterface $realm = null,
    ) {
    }
}
