<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;

/**
 * The values of a realm to create or update.
 *
 * The password is write-only: null or an empty string keeps the current one, any other value replaces it (hashed).
 * fromRealm() never reads it back.
 */
final class RealmInput
{
    /**
     * @param Collection<int, User> $users
     */
    public function __construct(
        public string $name = '',
        public string $type = RealmInterface::TYPE_PLAIN_PASSWORD,
        public string $behaviour = RealmInterface::BEHAVIOUR_NONE,
        #[\SensitiveParameter] public ?string $plainPassword = null,
        public ?string $role = null,
        public ?string $serializationGroup = null,
        public Collection $users = new ArrayCollection(),
    ) {
    }

    public static function fromRealm(Realm $realm): self
    {
        return new self(
            $realm->getName(),
            $realm->getType(),
            $realm->getBehaviour(),
            null,
            $realm->getRole(),
            $realm->getSerializationGroup(),
            new ArrayCollection($realm->getUsers()->toArray()),
        );
    }
}
