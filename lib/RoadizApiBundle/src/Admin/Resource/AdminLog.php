<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Monolog\Level;
use RZ\Roadiz\ApiBundle\Repository\AdminLogRepository;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An entry of the history of an entity (`/api/admin/{resource}/{id}/logs`): about the entity
 * itself or one of the entities of its history (the node-sources of a node…), or of the global
 * history (`/api/admin/logs`). The IP address and the raw additional data (user email…) are only
 * exposed with ROLE_ACCESS_LOGS, the IP address never in the global history.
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
        /** Null without ROLE_ACCESS_LOGS, and in the global history. */
        public ?string $clientIp,
        /** Raw context of the entry (user email, entity title…). Null without ROLE_ACCESS_LOGS. */
        public ?array $additionalData,
    ) {
    }

    public static function fromEntity(Log $log, bool $withClientIp, bool $withAdditionalData): self
    {
        $entityClass = $log->getEntityClass();
        if (null !== $entityClass && str_starts_with($entityClass, AdminLogRepository::PROXY_PREFIX)) {
            $entityClass = substr($entityClass, \strlen(AdminLogRepository::PROXY_PREFIX));
        }

        return new self(
            $log,
            (int) $log->getId(),
            $log->getDatetime(),
            $log->getLevel(),
            Level::tryFrom($log->getLevel())?->getName(),
            $log->getMessage(),
            $log->getChannel(),
            $log->getUsername(),
            $log->getUserId(),
            $entityClass,
            null !== $log->getEntityId() ? (string) $log->getEntityId() : null,
            $withClientIp ? $log->getClientIp() : null,
            $withAdditionalData ? $log->getAdditionalData() : null,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->log;
    }
}
