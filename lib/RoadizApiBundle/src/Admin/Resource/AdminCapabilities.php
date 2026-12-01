<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Subject-less rights of the current actor (`GET /api/admin/capabilities`). Rights on a given
 * object are read with `?node=`.
 */
final readonly class AdminCapabilities implements AdminResourceInterface
{
    /**
     * @param list<string>        $roles
     * @param array<string, bool> $attributes
     */
    public function __construct(
        private User $user,
        /** Version of the administration API contract: it versions the attribute list. */
        public string $apiVersion,
        /** Effective roles of the current user, role hierarchy applied. */
        public array $roles,
        /**
         * Subject-less node attributes (SEARCH, READ_AT_ROOT, CREATE_AT_ROOT) granted to this token:
         * write attributes are false for a read-only token.
         */
        public array $attributes,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
