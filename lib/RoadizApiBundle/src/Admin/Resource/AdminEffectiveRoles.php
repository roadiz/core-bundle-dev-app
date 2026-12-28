<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Roles a user or a group reaches through the role hierarchy, with what gives each of them
 * (`/api/admin/users/{id}/effective_roles`, `/api/admin/groups/{id}/effective_roles`).
 *
 * @internal
 */
final readonly class AdminEffectiveRoles implements AdminResourceInterface
{
    /**
     * @param list<array{role: string, direct: bool, groups: list<array{id: int, name: string}>, includedIn: list<string>}> $roles
     */
    public function __construct(
        private User|Group $subject,
        /** Id of the user or group. */
        public int $id,
        /** False when the user has groups the current user may not read: their roles are left out. */
        public bool $complete,
        /**
         * Roles sorted by name: `role`, `direct` (given to the user or group itself), `groups` (groups of the user
         * holding it) and `includedIn` (the other listed roles directly including it). Nothing gives ROLE_DEFAULT: every
         * user has it.
         */
        public array $roles,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User|Group
    {
        return $this->subject;
    }
}
