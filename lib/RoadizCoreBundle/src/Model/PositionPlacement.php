<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Model;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\PositionedInterface;

/**
 * Where to move a positioned entity among its siblings: first, last, or before or after another sibling. The service
 * that moves it checks that the reference is a sibling.
 */
final readonly class PositionPlacement
{
    public const string FIRST = 'first';
    public const string LAST = 'last';
    public const string BEFORE = 'before';
    public const string AFTER = 'after';

    private function __construct(
        public string $position,
        public (PositionedInterface&PersistableInterface)|null $reference = null,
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

    public static function before(PositionedInterface&PersistableInterface $reference): self
    {
        return new self(self::BEFORE, $reference);
    }

    public static function after(PositionedInterface&PersistableInterface $reference): self
    {
        return new self(self::AFTER, $reference);
    }

    /**
     * The position to give to the moved entity: positions are renumbered on flush.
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
