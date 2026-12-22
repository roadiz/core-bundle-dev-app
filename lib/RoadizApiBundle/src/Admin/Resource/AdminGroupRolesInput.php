<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `PUT /api/admin/groups/{id}/roles` (UserGroupManager::setGroupRoles): the roles of the group, replacing its
 * current ones.
 *
 * @internal
 */
final class AdminGroupRolesInput
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public array $roles = [],
    ) {
    }
}
