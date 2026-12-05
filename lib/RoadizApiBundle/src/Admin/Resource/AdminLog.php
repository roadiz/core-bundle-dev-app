<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An entry of the history of an entity (`/api/admin/{resource}/{id}/logs`): about the entity
 * itself or one of the entities of its history (the node-sources of a node…). The IP address and
 * the raw additional data (user email…) are only exposed with ROLE_ACCESS_LOGS.
 */
final readonly class AdminLog implements AdminResourceInterface
{
    /**
     * @param array<string, mixed>|null $additionalData
     */
    public function __construct(
        private Log $log,
        public int $id,
        public \DateTime $loggedAt,
        /** Monolog level: 100 debug, 200 info, 250 notice, 300 warning, 400 error… */
        public int $level,
        /** Monolog level name (`INFO`, `WARNING`…), null for an unknown level. */
        public ?string $levelName,
        public string $message,
        public ?string $channel,
        public ?string $username,
        public int|string|null $userId,
        /** Class of the entity the entry is about (Doctrine proxy prefix removed). */
        public ?string $entityClass,
        public ?string $entityId,
        /** Null without ROLE_ACCESS_LOGS. */
        public ?string $clientIp,
        /** Raw context of the entry (user email, entity title…). Null without ROLE_ACCESS_LOGS. */
        public ?array $additionalData,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->log;
    }
}
