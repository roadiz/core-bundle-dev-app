<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Webhook;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Webhook;

/**
 * The values of a webhook to create or update.
 *
 * The secret is write-only: null keeps the current secret, an empty string removes it, any other value replaces it.
 * fromWebhook() never reads it back.
 */
final class WebhookInput
{
    public function __construct(
        public ?string $messageType = null,
        public ?string $description = null,
        public ?string $uri = null,
        public ?array $payload = null,
        #[\SensitiveParameter] public ?string $secret = null,
        public int $throttleSeconds = 60,
        public bool $automatic = false,
        public ?Node $rootNode = null,
    ) {
    }

    public static function fromWebhook(Webhook $webhook): self
    {
        return new self(
            $webhook->getMessageType(),
            $webhook->getDescription(),
            $webhook->getUri(),
            $webhook->getPayload(),
            null,
            $webhook->getThrottleSeconds(),
            $webhook->isAutomatic(),
            $webhook->getRootNode(),
        );
    }
}
