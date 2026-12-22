<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Webhook;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A webhook (`/api/admin/webhooks`). Its secret is write-only: never exposed, only `hasSecret`. No `updatedAt`: it
 * would tell whether a secret given again equals the stored one (Doctrine leaves an unchanged entity untouched), as
 * would the ETag.
 *
 * @internal
 */
final readonly class AdminWebhook implements AdminResourceInterface
{
    public function __construct(
        private Webhook $webhook,
        /** UUID. */
        public string $id,
        /** Message type: one of the message type classes of the back-office form. */
        public ?string $messageType,
        public ?string $description,
        /** URL called when the webhook is triggered. */
        public ?string $uri,
        /** Payload sent with the message, as stored. */
        public ?array $payload,
        /** Whether a secret is stored: the secret itself is write-only. */
        public bool $hasSecret,
        /** Minimum delay between two triggers, in seconds. */
        public int $throttleSeconds,
        /** Whether the webhook is triggered on content changes. */
        public bool $automatic,
        /** Node id under which content changes trigger an automatic webhook; null without root node or when not readable. */
        public ?int $rootNode,
        public ?\DateTimeInterface $lastTriggeredAt,
        public ?\DateTimeInterface $createdAt,
    ) {
    }

    public static function fromEntity(Webhook $webhook, bool $rootNodeReadable): self
    {
        return new self(
            $webhook,
            (string) ($webhook->getId() ?? throw new \LogicException('Only persisted webhooks are exposed.')),
            $webhook->getMessageType(),
            $webhook->getDescription(),
            $webhook->getUri(),
            $webhook->getPayload(),
            null !== $webhook->getSecret(),
            $webhook->getThrottleSeconds(),
            $webhook->isAutomatic(),
            $rootNodeReadable ? $webhook->getRootNode()?->getId() : null,
            $webhook->getLastTriggeredAt(),
            $webhook->getCreatedAt(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Webhook
    {
        return $this->webhook;
    }
}
