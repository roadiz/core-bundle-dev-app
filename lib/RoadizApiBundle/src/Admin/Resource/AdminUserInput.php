<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/users` (UserManager::create, which validates the values and votes the groups).
 *
 * @internal
 */
final class AdminUserInput
{
    /**
     * @param list<int> $groups
     */
    public function __construct(
        public string $email = '',
        public string $username = '',
        /** `en`, `fr` or null for the site default, as the back-office form. */
        public ?string $locale = null,
        /** Write-only; without it, the new user is invited by email to choose its own. */
        #[\SensitiveParameter]
        public ?string $plainPassword = null,
        /** Group ids, each one given by holding every role it reaches (GroupVoter::ASSIGN). */
        public array $groups = [],
    ) {
    }

    /**
     * The user to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): User
    {
        $user = new User();
        $user->setUsername($this->username);
        $user->setEmail($this->email);

        return $user;
    }
}
