<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Extension;

use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A bundle extending the administration API, listed in `extensions` of `GET /api/admin/me` and
 * `GET /api/admin/capabilities` with its own contract version and what the actor may create.
 * Roadiz core keeps `apiVersion`.
 *
 * @experimental the contract may still change
 */
#[AutoconfigureTag]
interface AdminExtensionInterface
{
    /**
     * Stable key, unique among the extensions, snake_case (e.g. `events_api`).
     */
    public function getName(): string;

    /**
     * Version of the extension's own admin contract (semantic versioning, e.g. `1.0.0`).
     */
    public function getVersion(): string;

    /**
     * Keys of the entities (resource short names) created without a parent that the actor may
     * create, to offer "New…" actions. Roles are checked here (ActorAuthorizationChecker), never
     * on the security token of the request. Not called for a read-only token.
     *
     * @return list<string>
     */
    public function getCreatableEntities(Actor $actor): array;
}
