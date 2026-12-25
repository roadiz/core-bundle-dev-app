<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\Loggable;

use Gedmo\Loggable\LoggableListener as BaseLoggableListener;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Logs versions under the username set with setUsername(), or else under the user
 * of the current security token, read at flush time. The explicit username and the
 * entries left by a failed flush are cleared between requests and messages.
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

    #[\Override]
    protected function getUsername(): ?string
    {
        // An actor provider keeps Gedmo precedence.
        if (null !== $this->actorProvider) {
            return parent::getUsername();
        }
        if (null !== $this->username) {
            return $this->username;
        }

        return $this->tokenStorage->getToken()?->getUser()?->getUserIdentifier();
    }

    #[\Override]
    public function reset(): void
    {
        // Gedmo documents the property as string, but it starts as null until setUsername() is called.
        // @phpstan-ignore assign.propertyType
        $this->username = null;
        // Indexed by object id, which PHP reuses: they would apply to unrelated objects.
        $this->pendingLogEntryInserts = [];
        $this->pendingRelatedObjects = [];
    }
}
