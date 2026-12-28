<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Effect;

use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\String\UnicodeString;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal for application services validating a detached copy of a stored entity
 */
final class UniqueViolations
{
    /**
     * A value as a case- and accent-insensitive unique index compares it (case, accents and trailing spaces ignored):
     * use it to find duplicates within one import before the database refuses them.
     */
    public static function collationKey(string $value): string
    {
        return (new UnicodeString($value))->ascii()->trimEnd()->lower()->toString();
    }

    /**
     * Drops the uniqueness violations found only on $stored itself: the validated copy is not the stored entity,
     * and the database collation may ignore case and accents.
     *
     * @param iterable<ConstraintViolationInterface> $violations
     */
    public static function withoutOwnDuplicates(iterable $violations, ?object $stored): ConstraintViolationList
    {
        $kept = new ConstraintViolationList();
        foreach ($violations as $violation) {
            if (!self::isOwnDuplicate($violation, $stored)) {
                $kept->add($violation);
            }
        }

        return $kept;
    }

    private static function isOwnDuplicate(ConstraintViolationInterface $violation, ?object $stored): bool
    {
        $found = $violation->getCause();
        if (null === $stored || UniqueEntity::NOT_UNIQUE_ERROR !== $violation->getCode() || !is_iterable($found)) {
            return false;
        }
        foreach ($found as $entity) {
            if ($entity !== $stored) {
                return false;
            }
        }

        return true;
    }
}
