<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Catalogue of the roles of the role hierarchy (`GET /api/admin/roles`), each with whether the current token may
 * give it: a role is only given by who holds it.
 *
 * @internal
 */
final readonly class AdminRoles implements AdminResourceInterface
{
    /**
     * @param list<array{role: string, assignable: bool, includes: list<string>}> $roles
     */
    public function __construct(
        private User $user,
        /** Roles sorted by name: `role`, `assignable` (held by the current token, role hierarchy applied) and `includes` (roles it directly includes, which may include others). */
        public array $roles,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
