<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Document counts of many folders (`/api/admin/folders/document_counts?id[]=`), for folder lists and trees.
 *
 * @internal
 */
final readonly class AdminFolderDocumentCounts implements AdminResourceInterface
{
    /**
     * @param \ArrayObject<string, array{direct: int, subtree: int}> $items
     */
    public function __construct(
        private User $user,
        /**
         * Counts by folder id, for the requested folders the user may read: `direct` readable documents filed in the
         * folder itself, `subtree` in the folder or its descendants, a document filed several times counted once.
         */
        public \ArrayObject $items,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
