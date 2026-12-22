<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * What can be logged, or kept by the failure transport, of a failed HTTP request. The messages of the HTTP client
 * hold the effective URL, which may be a credential by itself: only the exception class, the status code and the
 * host are told. Never keep the exception as a previous one.
 */
final class HttpFailure
{
    public static function describe(\Throwable $exception, ?string $url = null): string
    {
        $description = $exception::class;
        if ($exception instanceof HttpExceptionInterface) {
            $description .= sprintf(', HTTP %d', $exception->getResponse()->getInfo('http_code'));
        }
        if (null !== $url) {
            $description .= sprintf(', host %s', self::host($url));
        }
        // Tells which configuration or data is wrong; an HTTP client exception can be of this type too.
        if ($exception instanceof \InvalidArgumentException && !$exception instanceof ExceptionInterface) {
            $description .= ': '.$exception->getMessage();
        }

        return $description;
    }

    public static function host(string $url): string
    {
        $host = parse_url($url, \PHP_URL_HOST);

        return \is_string($host) ? $host : 'unknown';
    }
}
