<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Security;

final class LocalPath
{
    /**
     * Whether a user-provided redirection target (referer) is a path on this host: it starts with a
     * single "/" (not "//" nor "/\") and holds no control character. Browsers drop tabs and newlines
     * from URLs, so "/\t/example.com" would become the protocol-relative "//example.com".
     *
     * @phpstan-assert-if-true string $path
     */
    public static function isLocal(mixed $path): bool
    {
        return \is_string($path) && 1 === preg_match('#^/(?![/\\\\])[^\x00-\x1F\x7F]*$#D', $path);
    }
}
