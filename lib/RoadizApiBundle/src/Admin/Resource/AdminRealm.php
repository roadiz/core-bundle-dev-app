<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A realm (`/api/admin/realms`). The password is write-only: never exposed, only `hasPassword`.
 *
 * @internal
 */
final readonly class AdminRealm implements AdminResourceInterface
{
    /**
     * @param list<int> $users
     */
    public function __construct(
        private Realm $realm,
        public int $id,
        /** Unique name: letters, digits, `_` and spaces. */
        public string $name,
        /** `plain_password` (`?password=` query), `bearer_role` or `bearer_user`. */
        public string $type,
        /** `none`, `deny` or `hide_blocks`, applied to the public API web responses. */
        public string $behaviour,
        /** Whether a password is stored, whatever the type. */
        public bool $hasPassword,
        /** Role of a `bearer_role` realm. */
        public ?string $role,
        /** Serialization group added to the API normalization context of the granted users. */
        public ?string $serializationGroup,
        /** User ids of a `bearer_user` realm. */
        public array $users,
    ) {
    }

    public static function fromEntity(Realm $realm): self
    {
        $users = array_values(array_map(fn (User $user): int => (int) $user->getId(), $realm->getUsers()->toArray()));
        sort($users);

        return new self(
            $realm,
            $realm->getId() ?? throw new \LogicException('Only persisted realms are exposed.'),
            $realm->getName(),
            $realm->getType(),
            $realm->getBehaviour(),
            !\in_array($realm->getPlainPassword(), [null, ''], true),
            $realm->getRole(),
            $realm->getSerializationGroup(),
            $users,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Realm
    {
        return $this->realm;
    }
}
