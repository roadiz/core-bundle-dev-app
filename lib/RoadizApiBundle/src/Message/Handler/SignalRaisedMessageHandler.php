<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message\Handler;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Message\SignalRaisedMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Default handler: only logs, so that the message always has a handler. Projects add their own handlers
 * (Symfony Notifier to email, Slack, Teams…), which Messenger calls too.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class SignalRaisedMessageHandler
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SignalRaisedMessage $message): void
    {
        $this->logger->debug('Signal "{name}" has items to check.', [
            'name' => $message->signalName,
            'viewId' => $message->viewId,
            'recipientIds' => $message->recipientIds,
        ]);
    }
}
