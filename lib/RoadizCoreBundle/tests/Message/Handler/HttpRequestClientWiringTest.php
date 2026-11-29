<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Message\Handler;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use RZ\Roadiz\CoreBundle\Message\GuzzleRequestMessage;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Exercises the real container wiring: admin-set webhook URIs must keep the private-network
 * guard, while reverse-proxy purges target configured hosts (often a private Docker address)
 * and must reach them. No response comes from a real host: http_client is a mock.
 */
final class HttpRequestClientWiringTest extends KernelTestCase
{
    /**
     * MCAST-TEST-NET (RFC 6676): not blocked by the guard, yet unreachable over TCP, so a client
     * that bypasses http_client sends nothing anywhere.
     */
    private const PUBLIC_WEBHOOK_URI = 'http://233.252.0.1/hook';

    /**
     * Requests seen by the mock. Counted here, not with getRequestsCount(): withOptions() clones
     * MockHttpClient, and the clone keeps its own counter.
     *
     * @var list<array{string, string}>
     */
    private array $requests = [];
    private MockResponse $response;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->response = new MockResponse('{}');
        static::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url) {
            $this->requests[] = [$method, $url];

            return $this->response;
        }));
    }

    public static function privateWebhookUriProvider(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:1/hook'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'private network' => ['http://10.0.0.5/hook'],
        ];
    }

    /**
     * @dataProvider privateWebhookUriProvider
     */
    public function testWebhookToPrivateNetworkIsBlocked(string $uri): void
    {
        $exception = $this->handleAndCatch(new GenericJsonPostMessage($uri));

        self::assertNotNull($exception, 'Webhook to a private address must be refused.');
        self::assertStringContainsString('is blocked', $this->flattenMessages($exception));
        self::assertCount(0, $this->requests);
    }

    public function testWebhookToPublicHostIsSent(): void
    {
        $exception = $this->handleAndCatch(new GenericJsonPostMessage(self::PUBLIC_WEBHOOK_URI, ['id' => 1]));
        if (null !== $exception) {
            self::fail($this->flattenMessages($exception));
        }

        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->response->getRequestMethod());
        self::assertSame(self::PUBLIC_WEBHOOK_URI, $this->response->getRequestUrl());
        self::assertSame('{"id":1}', $this->response->getRequestOptions()['body']);
    }

    public static function errorStatusProvider(): array
    {
        return [[404], [500]];
    }

    /**
     * Guzzle refused 4xx/5xx responses (http_errors): the guarded client must keep doing so.
     *
     * @dataProvider errorStatusProvider
     */
    public function testWebhookErrorStatusIsRefused(int $status): void
    {
        $this->response = new MockResponse('', ['http_code' => $status]);

        $exception = $this->handleAndCatch(new GenericJsonPostMessage(self::PUBLIC_WEBHOOK_URI));

        self::assertCount(1, $this->requests);
        self::assertNotNull($exception, sprintf('A %d webhook response must be refused.', $status));
        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $exception->getPrevious());
    }

    /**
     * Purge hosts come from configuration (VARNISH_URL is often a private Docker host): they must
     * not go through the guard (regression fixed on 2.7 by 88167db0). Nothing listens on port 1,
     * so a raw connection attempt fails right away with a Guzzle connect error.
     */
    public function testReverseProxyPurgeToPrivateHostIsNotBlocked(): void
    {
        $exception = $this->handleAndCatch(new GuzzleRequestMessage(new Request('BAN', 'http://127.0.0.1:1/')));

        self::assertNotNull($exception);
        self::assertStringNotContainsString('is blocked', $this->flattenMessages($exception));
        self::assertInstanceOf(ConnectException::class, $exception->getPrevious()?->getPrevious());
    }

    private function handleAndCatch(object $message): ?HandlerFailedException
    {
        /** @var MessageBusInterface $bus */
        $bus = static::getContainer()->get(MessageBusInterface::class);
        try {
            // ReceivedStamp: handle now, as the async worker would, instead of sending to the Redis transport.
            $bus->dispatch($message, [new ReceivedStamp('async')]);
        } catch (HandlerFailedException $exception) {
            return $exception;
        }

        return null;
    }

    private function flattenMessages(\Throwable $exception): string
    {
        $messages = [];
        for ($e = $exception; null !== $e; $e = $e->getPrevious()) {
            $messages[] = $e->getMessage();
        }

        return implode("\n", $messages);
    }
}
