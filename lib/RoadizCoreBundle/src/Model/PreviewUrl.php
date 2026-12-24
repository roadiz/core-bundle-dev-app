<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Model;

/**
 * Absolute preview URL of a node-source or another object, carrying a preview JWT until $expiresAt.
 */
final readonly class PreviewUrl
{
    public function __construct(
        public string $url,
        /** Whether the URL carries a preview JWT (false when the user has no preview role). */
        public bool $signed,
        /** Expiration of the preview JWT, null when it has none (lexik `allow_no_expiration`) or none was issued. */
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }
}
