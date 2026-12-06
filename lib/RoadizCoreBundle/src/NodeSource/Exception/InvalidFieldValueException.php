<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource\Exception;

/**
 * A node-source field value that cannot be denormalized: wrong type, unknown reference or field type that
 * cannot be written. The message template and parameters are those of a validation violation.
 */
final class InvalidFieldValueException extends \InvalidArgumentException
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public readonly string $messageTemplate,
        public readonly array $parameters = [],
    ) {
        parent::__construct(strtr($messageTemplate, $parameters));
    }
}
