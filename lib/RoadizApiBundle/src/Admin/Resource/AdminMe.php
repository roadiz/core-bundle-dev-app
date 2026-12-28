<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * The current actor (`GET /api/admin/me`): who the personal token authenticates, with which
 * effective rights. Voted VIEW_OWN on the current token (ApiTokenVoter).
 *
 * Only identifiers and rights: no email, password, 2FA or security dates.
 *
 * @internal
 */
final readonly class AdminMe implements AdminResourceInterface
{
    /**
     * @param list<array{name: string, version: string, creatable: list<string>}>                                                  $extensions
     * @param list<string>                                                                                                         $roles      effective roles (role hierarchy applied)
     * @param array{id: int, nodeName: string}|null                                                                                $chroot
     * @param array{id: int, name: string, readOnly: bool, administration: bool, expiresAt: string, sessionExpiresAt: string|null} $token
     * @param array{unread: int}                                                                                                   $inbox
     */
    public function __construct(
        private ApiToken $currentToken,
        /** Version of the administration API contract (semantic versioning). */
        public string $apiVersion,
        /**
         * Bundles extending the administration API (AdminExtensionInterface), sorted by name:
         * `name`, `version` (the extension's own contract version) and `creatable` (keys of the
         * entities the token may create through it, sorted; empty for a read-only token).
         */
        public array $extensions,
        /** Id of the current user. */
        public int $id,
        /** Username of the current user. */
        public string $username,
        /** Effective roles of the token, role hierarchy applied: without administration, the administration roles and the roles reaching them are absent. */
        public array $roles,
        /** Node chroot of the current user: only this node and its descendants are readable. */
        public ?array $chroot,
        /** Personal token authenticating the request: id, name, readOnly, administration, expiresAt, sessionExpiresAt (null unless issued to a browser application). */
        public array $token,
        /** Inbox of the current user: unread entries, archived ones excluded. */
        public array $inbox,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): ApiToken
    {
        return $this->currentToken;
    }
}
