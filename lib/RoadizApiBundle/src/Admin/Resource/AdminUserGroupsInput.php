<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PUT /api/admin/users/{id}/groups` (UserGroupManager::setUserGroups): the groups of the user, replacing its
 * current ones.
 *
 * @internal
 */
final readonly class AdminUserGroupsInput
{
    /**
     * @param list<mixed> $groups validated as positive integers: the serializer does not check collection items
     */
    public function __construct(
        /** Group ids (a repeated id is kept once); `[]` to remove the user from every group. */
        #[Assert\All([new Assert\NotNull(), new Assert\Type('integer'), new Assert\Positive()])]
        public array $groups,
    ) {
    }
}
