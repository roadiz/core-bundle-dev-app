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

    /**
     * Violations, changes and warnings of several checks, in order. The last change of a property path wins.
     */
    public static function merge(self ...$results): self
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach ($results as $result) {
            $violations->addAll($result->violations);
            $changes = [...$changes, ...$result->changes];
            $warnings = [...$warnings, ...$result->warnings];
        }

        return new self($violations, $changes, $warnings);
    }

    /**
     * Changes from a set of values to another, strictly compared, in the order of the new values. A field missing in the
     * former values is a change from null; one missing in the new values is not reported.
     *
     * Reports the values: never give it a secret or a password, whose change is written by its service as
     * `{from: null, to: null}`.
     *
     * @param string               $path prefix of the property paths, with its separator
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(string $path, array $from, array $to): array
    {
        $changes = [];
        foreach ($to as $field => $value) {
            $previous = $from[$field] ?? null;
            if ($previous !== $value) {
                $changes[$path.$field] = ['from' => $previous, 'to' => $value];
            }
        }

        return $changes;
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
