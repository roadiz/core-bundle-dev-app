<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Rights of the current actor (`GET /api/admin/capabilities`): subject-less ones, or rights on a
 * node with `?node={id}`, and what it may create there.
 *
 * @internal
 */
final readonly class AdminCapabilities implements AdminResourceInterface
{
    /**
     * @param list<array{name: string, version: string, creatable: list<string>}> $extensions
     * @param list<string>                                                        $roles
     * @param array<string, bool>                                                 $attributes
     * @param array{nodeTypes: list<string>, entities: list<string>}              $creatable
     */
    public function __construct(
        private User $user,
        /** Version of the administration API contract: it versions the attribute list. */
        public string $apiVersion,
        /**
         * Bundles extending the administration API (AdminExtensionInterface), sorted by name:
         * `name`, `version` (the extension's own contract version) and `creatable` (keys of the
         * entities the token may create through it, sorted; empty for a read-only token and with
         * `node`).
         */
        public array $extensions,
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
        /**
         * What this token may create, both lists empty for a read-only token. `nodeTypes`:
         * names of the node-types creatable at the root (visible ones, CREATE_AT_ROOT), or under
         * `node` (the ones proposed for its children and allowed by its node-type `allowedChildren`,
         * CREATE; empty when none), sorted by name. `entities`: keys of
         * the entities created without a parent (`attribute_groups`, `attributes`, `custom_forms`, `documents`, `folders`, `groups`,
         * `node_type_decorators`, `realms`, `setting_groups`, `settings`, `tags`, `translations`, `users`, `webhooks`) whose creation role is granted, empty with
         * `node`.
         */
        public array $creatable,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
