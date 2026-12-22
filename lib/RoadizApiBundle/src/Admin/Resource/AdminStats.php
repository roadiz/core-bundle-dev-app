<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Content counts (`GET /api/admin/stats`): every number only counts what the current user may
 * list.
 *
 * @internal
 */
final readonly class AdminStats implements AdminResourceInterface
{
    /**
     * @param array{total: int, byNodeType: list<array<string, int|string>>, byStatus: list<array<string, int|string>>, sourcesByLocale: list<array<string, int|string>>}|null $nodes
     * @param array{total: int, byMimeType: list<array<string, int|string>>}|null                                                                                              $documents
     */
    public function __construct(
        private User $user,
        /** Node id of `?under=`, null for every readable node. */
        public ?int $under,
        /**
         * Readable nodes (chroot, and `under` subtree), deleted nodes excluded: total, counts by
         * node-type and by status, and their node-sources by locale. Null without ROLE_ACCESS_NODES.
         */
        public ?array $nodes,
        /**
         * Documents listed by `/api/admin/documents` (`under` does not apply): total and counts by
         * mime type. Null without ROLE_ACCESS_DOCUMENTS.
         */
        public ?array $documents,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
