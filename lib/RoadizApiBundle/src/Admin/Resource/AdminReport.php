<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An editorial report the current user may run (`GET /api/admin/reports`), see
 * AdminReportInterface.
 */
final readonly class AdminReport implements AdminResourceInterface
{
    /**
     * @param list<array{name: string, required: bool, description: string}> $parameters
     */
    public function __construct(
        private User $user,
        /** Run it with `/api/admin/reports/{key}`. */
        #[ApiProperty(identifier: true)]
        public string $key,
        public string $label,
        public string $description,
        /** Accepted query parameters (`name`, `required`, `description`), pagination excepted. */
        public array $parameters,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
