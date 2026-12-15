<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm\Message;

use RZ\Roadiz\CoreBundle\Message\AsyncMessage;

/**
 * Sends the CRM webhook of a custom form answer, from a Messenger worker.
 *
 * Holds the answer identifier only: the webhook configuration may hold provider credentials, and is read from the
 * custom form when the message is handled, so that queued and failed messages never store it nor use a stale one.
 */
final readonly class CustomFormWebhookMessage implements AsyncMessage
{
    public function __construct(
        private int $customFormAnswerId,
    ) {
    }

    public function getCustomFormAnswerId(): int
    {
        return $this->customFormAnswerId;
    }
}
