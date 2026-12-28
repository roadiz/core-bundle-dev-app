<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Public details of a user, as UserManager::updateDetails() sets them.
 */
final class UserDetailsInput
{
    public function __construct(
        public ?string $publicName = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $company = null,
        public ?string $pictureUrl = null,
    ) {
    }

    public static function fromUser(User $user): self
    {
        return new self(
            $user->getPublicName(),
            $user->getFirstName(),
            $user->getLastName(),
            $user->getCompany(),
            $user->getPictureUrl(),
        );
    }
}
