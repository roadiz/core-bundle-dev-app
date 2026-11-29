<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Message\Handler;

use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\ReverseProxyCacheEventSubscriber;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Exercises the real container wiring: reverse-proxy purges target configured hosts
 * (often a private Docker address) and must reach them, while admin-set webhook URIs
 * must keep the private-network guard. No real network call: http_client is a mock.
 */
final class HttpRequestClientWiringTest extends KernelTestCase
{
    private MockHttpClient $httpClient;
    private MockResponse $response;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->httpClient = new MockHttpClient($this->response = new MockResponse());
        static::getContainer()->set('http_client', $this->httpClient);
    }

    public function testReverseProxyBanToPrivateHostIsSent(): void
    {
        $subscriber = new ReverseProxyCacheEventSubscriber(
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', '10.0.0.5', 'example.test', 3)]),
            $this->getReceivingBus(),
            new NullLogger(),
        );

        $subscriber->onBanRequest(new CachePurgeRequestEvent());

        self::assertSame(1, $this->httpClient->getRequestsCount());
        self::assertSame('BAN', $this->response->getRequestMethod());
        self::assertSame('http://10.0.0.5/', $this->response->getRequestUrl());
    }

    public function testWebhookToPrivateNetworkIsBlocked(): void
    {
        try {
            // ReceivedStamp: handle now, as the async worker would, instead of sending to the transport.
            $this->getBus()->dispatch(
                new GenericJsonPostMessageInterface('http://10.0.0.5/hook'),
                [new ReceivedStamp('async')],
            );
            self::fail('Webhook to a private address must be refused.');
        } catch (HandlerFailedException) {
        }

        self::assertSame(0, $this->httpClient->getRequestsCount());
    }

    private function getBus(): MessageBusInterface
    {
        /** @var MessageBusInterface $bus */
        $bus = static::getContainer()->get(MessageBusInterface::class);

        return $bus;
    }

    /**
     * The test async transport is Redis: stamp every message as received so the real bus
     * handles it right away, as the worker would.
     */
    private function getReceivingBus(): MessageBusInterface
    {
        $bus = $this->getBus();

        return new class($bus) implements MessageBusInterface {
            public function __construct(private readonly MessageBusInterface $bus)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->bus->dispatch($message, [...$stamps, new ReceivedStamp('async')]);
            }
        };
    }
}
