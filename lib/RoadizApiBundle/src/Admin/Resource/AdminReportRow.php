<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * An item of an editorial report (`GET /api/admin/reports/{key}`): its values are serialized as
 * they are, by AdminReportRowNormalizer, their shape depending on the report.
 *
 * @internal
 */
final readonly class AdminReportRow implements AdminResourceInterface
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(
        private User $user,
        public array $values,
    ) {
    }

    #[\Override]
    public function getEntity(): User
    {
        return $this->user;
    }
}
