<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Effect;

use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Places the violation of one entry of an imported file under the path of that entry.
 *
 * @internal shared by the import plans of the application services
 */
final class ImportViolation
{
    /**
     * @param string $prefix the path of the entry, e.g. "[2]" or "[2][settingGroup]"
     */
    public static function atPath(ConstraintViolationInterface $violation, string $prefix): ConstraintViolation
    {
        $property = $violation->getPropertyPath();

        return new ConstraintViolation(
            $violation->getMessage(),
            $violation->getMessageTemplate(),
            $violation->getParameters(),
            $violation->getRoot(),
            '' !== $property ? $prefix.'['.$property.']' : $prefix,
            $violation->getInvalidValue(),
            $violation->getPlural(),
            $violation->getCode(),
            $violation instanceof ConstraintViolation ? $violation->getConstraint() : null,
            $violation instanceof ConstraintViolation ? $violation->getCause() : null,
        );
    }
}
