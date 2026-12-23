<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Message\HttpFailure;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessageInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
final readonly class HttpRequestMessageHandler
{
    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(HttpRequestMessageInterface $message): void
    {
        try {
            $this->logger->debug(sprintf(
                'HTTP request executed: %s %s',
                $message->getMethod(),
                HttpFailure::host($message->getUri())
            ));
            $response = $this->client->request(
                $message->getMethod(),
                $message->getUri(),
                $message->getOptions() + ['max_duration' => 30],
            );
            // Throws on an error status, unlike getStatusCode().
            $response->getHeaders();
        } catch (ClientExceptionInterface $exception) {
            // Request timeout, too early, too many requests: retried.
            if (\in_array($exception->getResponse()->getStatusCode(), [408, 425, 429], true)) {
                throw new TransportException(HttpFailure::describe($exception, $message->getUri()));
            }
            throw new UnrecoverableMessageHandlingException(HttpFailure::describe($exception, $message->getUri()));
        } catch (ExceptionInterface $exception) {
            // Retried, without the original exception: its message holds the URL, which may be a credential.
            throw new TransportException(HttpFailure::describe($exception, $message->getUri()));
        }
    }
}
