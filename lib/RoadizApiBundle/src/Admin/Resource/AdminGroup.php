<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Group;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A user group (`/api/admin/groups`): its name, its roles and its member count; members are listed by
 * `/api/admin/groups/{id}/users`.
 *
 * @internal
 */
final readonly class AdminGroup implements AdminResourceInterface
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        private Group $group,
        public int $id,
        /** Unique name. */
        public string $name,
        /** Roles given to the members, as stored (the role hierarchy is not applied). */
        public array $roles,
        /** Number of members. */
        public int $userCount,
    ) {
    }

    public static function fromEntity(Group $group, int $userCount): self
    {
        return new self(
            $group,
            $group->getId() ?? throw new \LogicException('Only persisted groups are exposed.'),
            $group->getName(),
            array_values($group->getRoles()),
            $userCount,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Group
    {
        return $this->group;
    }
}
