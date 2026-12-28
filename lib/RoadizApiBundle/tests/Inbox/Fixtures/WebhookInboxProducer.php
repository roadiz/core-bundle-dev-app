<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures;

use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxEntryDescription;
use RZ\Roadiz\ApiBundle\Inbox\InboxProducerInterface;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Test inbox producer on webhooks, whose identifier is a UUID: the inbox refuses their entries.
 */
final readonly class WebhookInboxProducer implements InboxProducerInterface
{
    public const string TYPE = 'test_webhook';

    #[\Override]
    public function getType(): string
    {
        return self::TYPE;
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return Webhook::class;
    }

    #[\Override]
    public function describe(Actor $actor, InboxEntry $entry): ?InboxEntryDescription
    {
        return null;
    }
}
