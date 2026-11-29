<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Message\GuzzleRequestMessage;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessage;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HttpRequestMessageHandler implements MessageHandlerInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?HttpClientInterface $client = null
    ) {
    }

    public function __invoke(HttpRequestMessage $message): void
    {
        $this->logger->debug(sprintf(
            'HTTP request executed: %s %s',
            $message->getRequest()->getMethod(),
            $message->getRequest()->getUri()
        ));

        if ($message instanceof GuzzleRequestMessage) {
            // Cache purges: hosts come from configuration (VARNISH_URL is often a private Docker host).
            try {
                (new Client())->send($message->getRequest(), $message->getOptions());
            } catch (GuzzleException $exception) {
                throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
            }

            return;
        }

        $this->sendGuarded($message);
    }

    /**
     * Webhook URIs are admin-set but still attacker-reachable (SSRF pivot into the private network):
     * same guard as media finders. Like Guzzle (http_errors), 4xx and 5xx responses are refused.
     */
    private function sendGuarded(HttpRequestMessage $message): void
    {
        $options = $message->getOptions();
        $httpFactory = new HttpFactory();
        $client = new Psr18Client(
            (new NoPrivateNetworkHttpClient($this->client ?? HttpClient::create()))->withOptions([
                'timeout' => $options['timeout'] ?? 3,
                'headers' => $options['headers'] ?? [],
            ]),
            $httpFactory,
            $httpFactory
        );
        $request = $message->getRequest();

        try {
            $response = $client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }

        if ($response->getStatusCode() >= 400) {
            throw new UnrecoverableMessageHandlingException(sprintf(
                'HTTP request %s %s failed with status %d.',
                $request->getMethod(),
                $request->getUri(),
                $response->getStatusCode()
            ));
        }
    }
}
