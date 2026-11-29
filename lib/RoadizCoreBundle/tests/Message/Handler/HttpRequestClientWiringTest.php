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
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Exercises the real container wiring: reverse-proxy purges target configured hosts
 * (often a private Docker address) and must reach them, while admin-set webhook URIs
 * must keep the private-network guard.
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
            $this->getBus(),
            new NullLogger(),
        );

        $subscriber->onBanRequest(new CachePurgeRequestEvent());
        $this->consumeAsyncTransport();

        self::assertSame(1, $this->httpClient->getRequestsCount());
        self::assertSame('BAN', $this->response->getRequestMethod());
        self::assertSame('http://10.0.0.5/', $this->response->getRequestUrl());
    }

    public function testWebhookToPrivateNetworkIsBlocked(): void
    {
        try {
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

    private function consumeAsyncTransport(): void
    {
        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $sent = $transport->getSent();
        self::assertNotEmpty($sent);
        foreach ($sent as $envelope) {
            $this->getBus()->dispatch($envelope->with(new ReceivedStamp('async')));
        }
    }
}
