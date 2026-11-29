<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message;

/**
 * HTTP request to a cache endpoint taken from configuration (roadiz_core.reverseProxyCache),
 * often a private Docker host such as `varnish`. Sent with the raw HTTP client.
 *
 * Deliberately does not implement HttpRequestMessageInterface, so HttpRequestMessageHandler
 * (private-network guarded) does not handle it too. Never build it from user-supplied URIs.
 */
final readonly class CachePurgeHttpRequestMessage implements AsyncMessage
{
    private array $options;

    public function __construct(
        private string $method,
        private string $uri,
        array $options = [],
    ) {
        $this->options = array_merge([
            'timeout' => 3,
        ], $options);
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUri(): string
    {
        return $this->uri;
    }
}
