<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\Loggable;

use Gedmo\Loggable\LogEntryInterface;
use Gedmo\Loggable\LoggableListener as BaseLoggableListener;
use Gedmo\Loggable\Mapping\Event\LoggableAdapter;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Logs versions under the username set with setUsername(), or else under the user
 * of the current security token, read at flush time. The explicit username is
 * cleared between requests and messages.
 *
 * Registered as the "Gedmo\Loggable\LoggableListener" service.
 *
 * @extends BaseLoggableListener<object>
 */
#[Exclude]
final class LoggableListener extends BaseLoggableListener implements ResetInterface
{
    public function __construct(private readonly TokenStorageInterface $tokenStorage)
    {
        parent::__construct();
    }

    protected function createLogEntry($action, $object, LoggableAdapter $ea): ?LogEntryInterface
    {
        $explicitUsername = $this->username;
        if (null === $explicitUsername) {
            $this->username = $this->tokenStorage->getToken()?->getUser()?->getUserIdentifier();
        }
        try {
            return parent::createLogEntry($action, $object, $ea);
        } finally {
            $this->username = $explicitUsername;
        }
    }

    public function reset(): void
    {
        // Gedmo documents the property as string, but it starts as null until setUsername() is called.
        // @phpstan-ignore-next-line
        $this->username = null;
    }
}
