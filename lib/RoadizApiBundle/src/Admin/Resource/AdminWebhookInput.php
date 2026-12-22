<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Webhook;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/webhooks` (WebhookManager::create, which validates the values as the back-office form).
 *
 * @internal
 */
final class AdminWebhookInput
{
    public function __construct(
        /** Message type: one of the message type classes of the back-office form. */
        public ?string $messageType = null,
        public ?string $description = null,
        /** URL called when the webhook is triggered. */
        public ?string $uri = null,
        public ?array $payload = null,
        /** Write-only secret, never answered. */
        #[\SensitiveParameter] public ?string $secret = null,
        /** Minimum delay between two triggers, in seconds. */
        public int $throttleSeconds = 60,
        public bool $automatic = false,
        /** Root node id. */
        public ?int $rootNode = null,
    ) {
    }

    /**
     * The webhook to create, not persisted and without secret: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Webhook
    {
        return (new Webhook())->setDescription($this->description);
    }
}
