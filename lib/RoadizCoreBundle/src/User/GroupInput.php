<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use RZ\Roadiz\CoreBundle\Entity\Group;

/**
 * Name of a group, as UserGroupManager::createGroup() and updateGroup() set it.
 */
final class GroupInput
{
    public function __construct(
        public string $name = '',
    ) {
    }

    public static function fromGroup(Group $group): self
    {
        return new self($group->getName());
    }
}
