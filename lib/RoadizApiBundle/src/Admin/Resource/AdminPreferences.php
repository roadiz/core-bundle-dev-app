<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Back-office preferences of the current user (`/api/admin/me/preferences`): an opaque JSON
 * object owned by administration clients. Voted on the current user (UserVoter).
 *
 * @internal
 */
final readonly class AdminPreferences implements AdminResourceInterface
{
    /**
     * @param \ArrayObject<string, mixed> $preferences serialized as a JSON object, even when empty
     */
    public function __construct(
        private User $user,
        /** Opaque JSON object written by administration clients (display modes, visible filters, theme…). */
        public \ArrayObject $preferences,
        /** Date of the last change, null until the preferences are first saved. */
        public ?string $updatedAt,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
