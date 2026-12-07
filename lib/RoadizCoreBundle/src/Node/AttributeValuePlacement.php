<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\AttributeValue;

/**
 * Where to move an attribute value among the values of its node: first, last, or before or after another value of
 * the same node.
 */
final readonly class AttributeValuePlacement
{
    public const string FIRST = 'first';
    public const string LAST = 'last';
    public const string BEFORE = 'before';
    public const string AFTER = 'after';

    private function __construct(
        public string $position,
        public ?AttributeValue $reference = null,
    ) {
    }

    public static function first(): self
    {
        return new self(self::FIRST);
    }

    public static function last(): self
    {
        return new self(self::LAST);
    }

    public static function before(AttributeValue $reference): self
    {
        return new self(self::BEFORE, $reference);
    }

    public static function after(AttributeValue $reference): self
    {
        return new self(self::AFTER, $reference);
    }

    /**
     * The position to give to the moved value: positions are renumbered on flush.
     */
    public function resolvePosition(): float
    {
        return match ($this->position) {
            self::FIRST => -0.5,
            self::BEFORE => ($this->reference?->getPosition() ?? 0.0) - 0.5,
            self::AFTER => ($this->reference?->getPosition() ?? 0.0) + 0.5,
            default => 99999999.0,
        };
    }
}
