<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Group;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/groups` (UserGroupManager::createGroup).
 *
 * @internal
 */
final class AdminGroupInput
{
    public function __construct(
        /** Unique name, at most 250 characters. */
        public string $name = '',
    ) {
    }

    /**
     * The group to create, not persisted: the subject of the GROUP_CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Group
    {
        return (new Group())->setName($this->name);
    }
}
