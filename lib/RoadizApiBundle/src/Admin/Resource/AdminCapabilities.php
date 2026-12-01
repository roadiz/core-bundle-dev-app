<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Rights of the current actor (`GET /api/admin/capabilities`): subject-less ones, or rights on a
 * node with `?node={id}`.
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
        /** Node id of `?node=`, null for subject-less rights. */
        public ?int $node,
        /**
         * Node attributes granted to this token: subject-less ones (SEARCH, READ_AT_ROOT,
         * CREATE_AT_ROOT), or the node voter attributes on `node`. Write attributes are false for
         * a read-only token. The list is versioned by `apiVersion`.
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
