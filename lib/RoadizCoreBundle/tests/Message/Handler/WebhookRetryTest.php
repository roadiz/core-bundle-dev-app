<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\CustomForm\Message\CustomFormWebhookMessage;
use RZ\Roadiz\CoreBundle\CustomForm\Message\Handler\CustomFormWebhookMessageHandler;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\GenericHttpWebhookProvider;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Message\Handler\HttpRequestMessageHandler;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessage;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A failing webhook is retried as the transport strategy says (3 times by default), then kept in the failure
 * transport; at once when sending it again would give the same result.
 */
final class WebhookRetryTest extends TestCase
{
    private int $requests = 0;

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function siteWebhookProvider(): iterable
    {
        yield 'sent' => [200, 1, 0];
        yield 'server error' => [500, 4, 1];
        yield 'unreachable' => [0, 4, 1];
        yield 'too many requests' => [429, 4, 1];
        yield 'refused' => [404, 1, 1];
    }

    /**
     * @dataProvider siteWebhookProvider
     */
    public function testSiteWebhook(int $status, int $requests, int $failed): void
    {
        $handler = new HttpRequestMessageHandler($this->client($status), new NullLogger());

        self::assertSame($failed, $this->work(new HttpRequestMessage('POST', 'https://hooks.test/build'), $handler));
        self::assertSame($requests, $this->requests);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, int, int}>
     */
    public static function customFormWebhookProvider(): iterable
    {
        $config = ['url' => 'https://hooks.test/crm'];
        yield 'sent' => [$config, 200, 1, 0];
        yield 'server error' => [$config, 500, 4, 1];
        yield 'unreachable' => [$config, 0, 4, 1];
        yield 'wrong configuration' => [[], 200, 0, 1];
    }

    /**
     * @dataProvider customFormWebhookProvider
     *
     * @param array<string, mixed> $config
     */
    public function testCustomFormWebhook(array $config, int $status, int $requests, int $failed): void
    {
        $provider = new GenericHttpWebhookProvider($this->client($status), new NullLogger());
        $answer = (new CustomFormAnswer())->setCustomForm(
            (new CustomForm())->setWebhookEnabled(true)->setWebhookProvider($provider->getName())->setWebhookExtraConfig($config)
        );
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(CustomFormAnswer::class));
        $entityManager->method('find')->willReturn($answer);
        $managerRegistry = $this->createStub(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);
        $handler = new CustomFormWebhookMessageHandler(
            new CustomFormAnswerRepository($managerRegistry, $this->createStub(EventDispatcherInterface::class)),
            new CustomFormWebhookProviderRegistry([$provider]),
            new NullLogger(),
        );

        self::assertSame($failed, $this->work(new CustomFormWebhookMessage(1), $handler));
        self::assertSame($requests, $this->requests);
    }

    private function client(int $status): MockHttpClient
    {
        return new MockHttpClient(function () use ($status): MockResponse {
            ++$this->requests;

            return 0 === $status ? new MockResponse('', ['error' => 'unreachable']) : new MockResponse('', ['http_code' => $status]);
        });
    }

    /**
     * Runs a worker until the transport is empty.
     *
     * @return int the number of messages in the failure transport
     */
    private function work(object $message, callable $handler): int
    {
        $async = new InMemoryTransport();
        $failure = new InMemoryTransport();
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([$message::class => [$handler]]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(['async' => fn () => $async]),
            new ServiceLocator(['async' => fn () => new MultiplierRetryStrategy(delayMilliseconds: 0)]),
        ));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => fn () => $failure])));
        // Bounded whatever the handler does: an endless retry would exhaust the memory.
        $loops = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use (&$loops): void {
            if ($event->isWorkerIdle() || ++$loops > 10) {
                $event->getWorker()->stop();
            }
        });
        $async->send(new Envelope($message));

        (new Worker(['async' => $async], $bus, $dispatcher))->run(['sleep' => 0]);

        return \count($failure->getSent());
    }
}
