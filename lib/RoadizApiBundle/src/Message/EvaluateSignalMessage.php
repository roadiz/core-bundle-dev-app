<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message;

use RZ\Roadiz\CoreBundle\Message\AsyncMessage;

/**
 * Evaluates one signal for all its recipients (dispatched by `api:signals:evaluate`).
 */
final readonly class EvaluateSignalMessage implements AsyncMessage
{
    public function __construct(
        public int $signalId,
    ) {
    }
}
