<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Responses of the operations of a batch (`POST /api/admin/batch`), in order. AdminBatchProcessor renders them
 * as is: this class only describes the resource.
 *
 * @internal
 */
final readonly class AdminBatchResult implements AdminResourceInterface
{
    /**
     * @param list<array{status: int, body: mixed, etag?: string, location?: string}> $results
     */
    public function __construct(
        private User $user,
        /** Status, decoded body, and `ETag` and `Location` headers when sent, of each operation. */
        public array $results,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
