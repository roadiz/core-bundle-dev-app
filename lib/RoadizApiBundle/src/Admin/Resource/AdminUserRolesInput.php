<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PUT /api/admin/users/{id}/roles` (UserGroupManager::setUserRoles): the roles given to the user itself,
 * replacing its current ones (the roles of its groups are kept).
 *
 * @internal
 */
final readonly class AdminUserRolesInput
{
    /**
     * @param list<mixed> $roles validated as strings: the serializer does not check collection items
     */
    public function __construct(
        /** Role names (`ROLE_…`), a repeated one kept once; `[]` to remove every role of the user itself. */
        #[Assert\All([new Assert\NotNull(), new Assert\Type('string')])]
        public array $roles,
    ) {
    }
}
