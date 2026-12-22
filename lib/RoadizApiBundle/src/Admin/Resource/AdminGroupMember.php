<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A member of a group (`/api/admin/groups/{id}/users`): only its username, as the back-office group page; the account
 * itself is `user`, voted again when read.
 *
 * @internal
 */
final readonly class AdminGroupMember implements AdminResourceInterface
{
    public function __construct(
        private User $member,
        /** User id. */
        public int $id,
        public string $username,
        /** IRI of the account, `/api/admin/users/{id}`. */
        public string $user,
    ) {
    }

    public static function fromEntity(User $user): self
    {
        $id = $user->getId() ?? throw new \LogicException('Only persisted users are exposed.');

        return new self($user, $id, $user->getUsername(), \sprintf('/api/admin/users/%d', $id));
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->member;
    }
}
