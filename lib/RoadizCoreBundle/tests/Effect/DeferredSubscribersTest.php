<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Effect;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Cache\CloudflareProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Document\EventSubscriber\DocumentMessageDispatchSubscriber;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentFilesizeMessage;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\User\UserPasswordChangedEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\CloudflareCacheEventSubscriber;
use RZ\Roadiz\CoreBundle\EventSubscriber\RealmNodeInheritanceSubscriber;
use RZ\Roadiz\CoreBundle\EventSubscriber\ReverseProxyCacheEventSubscriber;
use RZ\Roadiz\CoreBundle\EventSubscriber\UserPasswordChangedNotificationSubscriber;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessageInterface;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Message\SearchRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Webhook\Exception\TooManyWebhookTriggeredException;
use RZ\Roadiz\CoreBundle\Webhook\Message\WebhookMessageFactoryInterface;
use RZ\Roadiz\CoreBundle\Webhook\ThrottledWebhookDispatcher;
use RZ\Roadiz\CoreBundle\Webhook\WebhookInterface;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Outside TransactionRunner, the migrated listeners hold their external effect
 * until the next flush outside a transaction, or the end of the request.
 */
final class DeferredSubscribersTest extends TestCase
{
    /**
     * @var list<object>
     */
    private array $sent = [];

    private DeferredEffects $effects;

    protected function setUp(): void
    {
        $this->sent = [];
        $this->effects = new DeferredEffects();
    }

    private function bus(): MessageBusInterface
    {
        return new class($this->sent) implements MessageBusInterface {
            /**
             * @param list<object> $sent
             */
            public function __construct(private array &$sent)
            {
            }

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };
    }

    private function flush(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));
        $this->effects->postFlush(new PostFlushEventArgs($entityManager));
    }

    private function nodeSource(int $id): NodesSources
    {
        $nodeSource = $this->createStub(NodesSources::class);
        $nodeSource->method('getId')->willReturn($id);
        $nodeSource->method('getFirstReachableParent')->willReturn($nodeSource);

        return $nodeSource;
    }

    /**
     * @return list<class-string>
     */
    private function sentClasses(): array
    {
        return array_map(fn (object $message) => $message::class, $this->sent);
    }

    public function testRealmInheritanceMessageWaitsForTheFlush(): void
    {
        $node = $this->createStub(Node::class);
        $node->method('getId')->willReturn(12);
        $subscriber = new RealmNodeInheritanceSubscriber($this->bus(), $this->effects);

        $subscriber->onNodeUpdated(new NodeUpdatedEvent($node));
        $subscriber->onNodeUpdated(new NodeUpdatedEvent($node));
        self::assertSame([], $this->sent);

        $this->flush();
        self::assertSame([SearchRealmNodeInheritanceMessage::class], $this->sentClasses());
        self::assertSame(12, $this->sent[0]->getNodeId());
    }

    public function testWithoutDeferredEffectsMessagesAreSentRightAway(): void
    {
        $node = $this->createStub(Node::class);
        $node->method('getId')->willReturn(12);

        (new RealmNodeInheritanceSubscriber($this->bus()))->onNodeUpdated(new NodeUpdatedEvent($node));

        self::assertSame([SearchRealmNodeInheritanceMessage::class], $this->sentClasses());
    }

    public function testDocumentMessagesWaitForTheEndOfTheRequest(): void
    {
        $document = $this->createStub(Document::class);
        $document->method('getId')->willReturn(5);
        $document->method('isLocal')->willReturn(true);
        $document->method('isCustomFormAttachment')->willReturn(false);
        $subscriber = new DocumentMessageDispatchSubscriber($this->bus(), $this->effects);

        $subscriber->onFilterDocumentEvent(new DocumentCreatedEvent($document));
        self::assertSame([], $this->sent);

        $this->effects->drain();
        self::assertCount(8, $this->sent);
        self::assertContains(DocumentFilesizeMessage::class, $this->sentClasses());
    }

    public function testReverseProxyPurgeWaitsButBanIsImmediate(): void
    {
        $subscriber = new ReverseProxyCacheEventSubscriber(
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', 'varnish', 'example.test', 3)]),
            $this->bus(),
            new NullLogger(),
            $this->effects,
        );

        $subscriber->onPurgeRequest(new NodesSourcesUpdatedEvent($this->nodeSource(7)));
        self::assertSame([], $this->sent);

        $subscriber->onBanRequest(new CachePurgeRequestEvent());
        self::assertSame([CachePurgeHttpRequestMessage::class], $this->sentClasses(), 'A BAN request is not tied to any change.');

        $this->flush();
        self::assertSame([CachePurgeHttpRequestMessage::class, PurgeReverseProxyCacheMessage::class], $this->sentClasses());
    }

    public function testCloudflarePurgeUsesTheUrlKnownAtEventTime(): void
    {
        $urls = ['https://example.test/before'];
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(function () use (&$urls): string {
            return array_shift($urls) ?? 'https://example.test/after';
        });
        $subscriber = new CloudflareCacheEventSubscriber(
            $this->bus(),
            new ReverseProxyCacheLocator([], new CloudflareProxyCache('cloudflare', 'zone', 'v4', 'bearer', null, null, 3)),
            $urlGenerator,
            new NullLogger(),
            $this->effects,
        );

        $subscriber->onPurgeRequest(new NodesSourcesUpdatedEvent($this->nodeSource(7)));
        self::assertSame([], $this->sent);

        $this->flush();
        self::assertCount(1, $this->sent);
        $message = $this->sent[0];
        self::assertInstanceOf(CachePurgeHttpRequestMessage::class, $message);
        self::assertStringContainsString('https:\/\/example.test\/before', $message->getOptions()['body']);
    }

    public function testWebhookIsThrottledNowAndSentAfterTheFlush(): void
    {
        $webhook = $this->createMock(WebhookInterface::class);
        $webhook->method('getId')->willReturn('hook-1');
        $webhook->method('doNotTriggerBefore')->willReturn(null);
        $webhook->expects(self::once())->method('setLastTriggeredAt');
        $messageFactory = $this->createStub(WebhookMessageFactoryInterface::class);
        $messageFactory->method('createMessage')->willReturn($this->createStub(HttpRequestMessageInterface::class));
        $dispatcher = new ThrottledWebhookDispatcher(
            $messageFactory,
            $this->bus(),
            new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage()),
            $this->effects,
        );

        $dispatcher->dispatch($webhook);
        self::assertSame([], $this->sent);

        try {
            $dispatcher->dispatch($webhook);
            self::fail('The rate limiter must still refuse a second trigger right away.');
        } catch (TooManyWebhookTriggeredException) {
        }

        $this->flush();
        self::assertCount(1, $this->sent);
    }

    public function testPasswordChangedEmailWaitsForTheFlush(): void
    {
        $notifier = new class implements NotifierInterface {
            public int $sent = 0;

            #[\Override]
            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
                ++$this->sent;
            }
        };
        $user = new User();
        $user->setEmail('user@example.test');
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://example.test/login');
        $subscriber = new UserPasswordChangedNotificationSubscriber(
            $notifier,
            $urlGenerator,
            new IdentityTranslator(),
            new NullLogger(),
            $this->effects,
        );

        $subscriber->onUserPasswordChanged(new UserPasswordChangedEvent($user));
        self::assertSame(0, $notifier->sent);

        $this->flush();
        self::assertSame(1, $notifier->sent);
    }
}
