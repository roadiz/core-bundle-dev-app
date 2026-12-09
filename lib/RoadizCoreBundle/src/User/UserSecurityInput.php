<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Account state of a user, as UserManager::updateSecurity() sets it: back-office forms bind to it, never to the
 * stored user.
 */
final class UserSecurityInput
{
    public function __construct(
        public bool $enabled = true,
        public bool $locked = false,
        public ?\DateTime $expiresAt = null,
        public ?\DateTime $credentialsExpiresAt = null,
    ) {
    }

    public static function fromUser(User $user): self
    {
        return new self(
            $user->isEnabled(),
            $user->isLocked(),
            null !== $user->getExpiresAt() ? clone $user->getExpiresAt() : null,
            null !== $user->getCredentialsExpiresAt() ? clone $user->getCredentialsExpiresAt() : null,
        );
    }

    /**
     * Whether a user in this state can log in, credentials expiration aside (a password request renews them).
     */
    public function isActive(): bool
    {
        return $this->enabled && !$this->locked && (null === $this->expiresAt || $this->expiresAt->getTimestamp() > time());
    }
}
