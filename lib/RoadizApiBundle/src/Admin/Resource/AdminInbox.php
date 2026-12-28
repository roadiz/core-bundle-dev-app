<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Inbox of the current user as a whole (`/api/admin/me/inbox/summary`, `read-all`), voted on its
 * user (InboxEntryVoter).
 *
 * @internal
 */
final readonly class AdminInbox implements AdminResourceInterface
{
    public function __construct(
        private User $user,
        /** Unread entries, archived ones excluded. */
        public int $unread,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
