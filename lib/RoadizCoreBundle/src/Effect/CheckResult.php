<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Effect;

use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Outcome of an application service check(): authorization passed, then validation violations,
 * the changes the operation would make and non-blocking warnings. A check never writes anything.
 */
final readonly class CheckResult
{
    /**
     * Planned changes are JSON-compatible values (scalars, lists of ids…), by property path.
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     * @param list<string>                                 $warnings
     */
    public function __construct(
        public ConstraintViolationListInterface $violations = new ConstraintViolationList(),
        public array $changes = [],
        public array $warnings = [],
    ) {
    }

    public function isValid(): bool
    {
        return 0 === $this->violations->count();
    }

    /**
     * @throws ValidationFailedException when there is any violation
     */
    public function throwIfInvalid(mixed $value): void
    {
        if (!$this->isValid()) {
            throw new ValidationFailedException($value, $this->violations);
        }
    }
}
