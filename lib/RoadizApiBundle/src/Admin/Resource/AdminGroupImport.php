<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\Group;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/groups/import` (UserGroupManager::import): the entries of `GET /api/admin/groups/export`.
 * Its response holds the imported groups, in the order of the entries.
 *
 * @internal
 */
final class AdminGroupImport
{
    /**
     * @param list<mixed> $groups
     */
    public function __construct(
        /** In the body, groups as exported (`name`, `roles`); in the response, the groups as `/api/admin/groups/{id}`. */
        #[ApiProperty(readableLink: true)]
        public array $groups = [],
    ) {
    }

    /**
     * A group to create, not persisted: the subject of the GROUP_CREATE vote (ROLE_ACCESS_GROUPS); the service votes
     * the imported roles and the existing groups gaining some.
     */
    #[Ignore]
    public function getEntity(): Group
    {
        return new Group();
    }
}
