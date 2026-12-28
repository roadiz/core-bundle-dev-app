<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message\Handler;

use RZ\Roadiz\ApiBundle\Message\EvaluateSignalMessage;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use RZ\Roadiz\ApiBundle\Signal\SignalEvaluator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class EvaluateSignalMessageHandler
{
    public function __construct(
        private SignalRepository $signalRepository,
        private SignalEvaluator $signalEvaluator,
    ) {
    }

    public function __invoke(EvaluateSignalMessage $message): void
    {
        // Deleted since it was scheduled: nothing to do.
        $signal = $this->signalRepository->find($message->signalId);
        if (null !== $signal) {
            $this->signalEvaluator->evaluate($signal);
        }
    }
}
