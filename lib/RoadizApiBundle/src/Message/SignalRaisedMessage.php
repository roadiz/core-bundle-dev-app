<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message;

use RZ\Roadiz\CoreBundle\Message\AsyncMessage;

/**
 * A signal has items to check for some of its recipients: their inbox entry was just created or reopened.
 * Dispatched once the entries are committed. Carries no item nor count: handlers tell the recipients that the
 * signal "name" has items to check, by the channel of their choice. The name is user input: escape it.
 */
final readonly class SignalRaisedMessage implements AsyncMessage
{
    /**
     * @param list<int> $recipientIds users whose entry was created or reopened
     */
    public function __construct(
        public int $viewId,
        public string $signalName,
        public array $recipientIds,
        /** API path of the items of the view. */
        public string $href,
    ) {
    }
}
