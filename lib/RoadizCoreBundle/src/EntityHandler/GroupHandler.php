<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EntityHandler;

use RZ\Roadiz\Core\Handlers\AbstractHandler;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;

/**
 * Handle operations with Group entities.
 *
 * @deprecated since 2.8, use UserGroupManager instead; will be removed in 3.0
 */
final class GroupHandler extends AbstractHandler
{
    private ?Group $group = null;

    public function getGroup(): Group
    {
        if (null === $this->group) {
            throw new \BadMethodCallException('Group is null');
        }

        return $this->group;
    }

    /**
     * @return $this
     */
    public function setGroup(Group $group): static
    {
        $this->group = $group;

        return $this;
    }

    /**
     * This method does not flush ORM. You'll need to manually call it.
     */
    public function diff(Group $newGroup): void
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Method "%s" is deprecated, use "%s" instead.', __METHOD__, UserGroupManager::class);
        if ('' != $newGroup->getName()) {
            $this->getGroup()->setName($newGroup->getName());
        }

        $existingRolesNames = $this->getGroup()->getRoles();

        foreach ($newGroup->getRoles() as $newRole) {
            if (false === in_array($newRole, $existingRolesNames)) {
                $this->getGroup()->setRoles([
                    ...$existingRolesNames,
                    $newRole,
                ]);
            }
        }
    }
}
