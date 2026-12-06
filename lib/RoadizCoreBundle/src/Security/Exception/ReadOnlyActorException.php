<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Exception;

use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A read-only actor may only check an operation, never run it.
 */
final class ReadOnlyActorException extends AccessDeniedException
{
    public function __construct(string $message = 'A read-only actor cannot run this operation.', ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
