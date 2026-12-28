<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Identifiers, password and locale of a user, as UserManager::create() and update() set them: back-office forms bind
 * to it, never to the stored user. Passwords are write-only: fromUser() never reads one back.
 */
final class UserInput
{
    /**
     * @param string|null $plainPassword   new password; null or empty keeps the current one, or invites a new user
     * @param string|null $currentPassword required to change the identifiers or the password of its own account, unless it
     *                                     has none
     */
    public function __construct(
        public string $email = '',
        public string $username = '',
        public ?string $locale = null,
        #[\SensitiveParameter]
        public ?string $plainPassword = null,
        #[\SensitiveParameter]
        public ?string $currentPassword = null,
    ) {
    }

    public static function fromUser(User $user): self
    {
        return new self((string) $user->getEmail(), $user->getUsername(), $user->getLocale());
    }

    public function hasPlainPassword(): bool
    {
        return null !== $this->plainPassword && '' !== $this->plainPassword;
    }
}
