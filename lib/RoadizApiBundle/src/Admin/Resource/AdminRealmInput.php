<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/realms` (RealmManager::create, which validates the values as the back-office form).
 *
 * @internal
 */
final class AdminRealmInput
{
    /**
     * @param list<int> $users
     */
    public function __construct(
        /** Unique name: letters, digits, `_` and spaces. */
        public string $name = '',
        /** `plain_password`, `bearer_role` or `bearer_user`. */
        public string $type = RealmInterface::TYPE_PLAIN_PASSWORD,
        /** `none`, `deny` or `hide_blocks`. */
        public string $behaviour = RealmInterface::BEHAVIOUR_NONE,
        /** Password of a `plain_password` realm, write-only. */
        #[\SensitiveParameter] public ?string $plainPassword = null,
        /** Role of a `bearer_role` realm, one the user holds. */
        public ?string $role = null,
        /** Serialization group, superadmins only. */
        public ?string $serializationGroup = null,
        /** User ids of a `bearer_user` realm. */
        public array $users = [],
    ) {
    }

    /**
     * The realm to create, not persisted and without password: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Realm
    {
        return (new Realm())->setName($this->name);
    }
}
