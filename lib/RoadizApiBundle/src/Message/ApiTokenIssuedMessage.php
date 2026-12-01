<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message;

use RZ\Roadiz\CoreBundle\Message\AsyncMessage;

/**
 * Notifies the owner of a newly issued personal API token. Carries the token id only, never
 * the secret.
 */
final readonly class ApiTokenIssuedMessage implements AsyncMessage
{
    public function __construct(
        private int $tokenId,
    ) {
    }

    public function getTokenId(): int
    {
        return $this->tokenId;
    }
}
