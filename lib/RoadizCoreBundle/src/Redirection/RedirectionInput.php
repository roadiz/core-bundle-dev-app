<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Redirection;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;

/**
 * The values of a redirection to create or update: a redirection points to a node-source or to an URI.
 */
final class RedirectionInput
{
    public function __construct(
        public string $query = '',
        public ?string $redirectUri = null,
        public int $type = 301,
        public ?NodesSources $redirectNodeSource = null,
    ) {
    }

    public static function fromRedirection(Redirection $redirection): self
    {
        return new self(
            $redirection->getQuery(),
            $redirection->getRedirectUri(),
            $redirection->getType(),
            $redirection->getRedirectNodeSource(),
        );
    }
}
