<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\Event;

final readonly class ReverseProxyCacheEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ReverseProxyCacheLocator $reverseProxyCacheLocator,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            CachePurgeRequestEvent::class => ['onBanRequest', 3],
            NodesSourcesUpdatedEvent::class => ['onPurgeRequest', 3],
            'workflow.node.completed' => ['onNodeWorkflowCompleted', 3],
        ];
    }

    private function supportConfig(): bool
    {
        return count($this->reverseProxyCacheLocator->getFrontends()) > 0;
    }

    public function onNodeWorkflowCompleted(Event $event): void
    {
        $node = $event->getSubject();
        if ($node instanceof Node) {
            if (!$this->supportConfig()) {
                return;
            }
            foreach ($node->getNodeSources() as $nodeSource) {
                $this->purgeNodesSources($nodeSource);
            }
        }
    }

    public function onBanRequest(CachePurgeRequestEvent $event): void
    {
        if (!$this->supportConfig()) {
            return;
        }

        foreach ($this->createBanRequests() as $name => $request) {
            $this->sendRequest($request);
            $event->addMessage(
                'Reverse proxy cache cleared.',
                self::class,
                'Reverse proxy cache ['.$name.']'
            );
        }
    }

    public function onPurgeRequest(NodesSourcesUpdatedEvent $event): void
    {
        if (!$this->supportConfig()) {
            return;
        }

        $this->purgeNodesSources($event->getNodeSource());
    }

    /**
     * @return CachePurgeHttpRequestMessage[]
     */
    private function createBanRequests(): array
    {
        $requests = [];
        foreach ($this->reverseProxyCacheLocator->getFrontends() as $frontend) {
            // Add protocol if host does not start with it
            if (!\str_starts_with($frontend->getHost(), 'http')) {
                // Use HTTP to be able to call Varnish from a Docker network
                $uri = 'http://'.$frontend->getHost();
            } else {
                $uri = $frontend->getHost();
            }
            $requests[$frontend->getName()] = new CachePurgeHttpRequestMessage(
                'BAN',
                $uri,
                [
                    'timeout' => 3,
                    'headers' => [
                        'Host' => $frontend->getDomainName(),
                    ],
                ]
            );
        }

        return $requests;
    }

    /**
     * Sent once the node-source changes are committed, so that the reverse proxy
     * does not cache the previous version again.
     */
    private function purgeNodesSources(NodesSources $nodeSource): void
    {
        $nodeSourceId = $nodeSource->getId();
        $message = new PurgeReverseProxyCacheMessage($nodeSourceId);
        $send = function () use ($message): void {
            try {
                $this->bus->dispatch(new Envelope($message));
            } catch (ExceptionInterface $exception) {
                $this->logger->error($exception->getMessage());
            }
        };
        if (null === $this->deferredEffects) {
            $send();

            return;
        }
        $this->deferredEffects->defer($send, null === $nodeSourceId ? null : PurgeReverseProxyCacheMessage::class.':'.$nodeSourceId, httpPurge: true);
    }

    private function sendRequest(CachePurgeHttpRequestMessage $requestMessage): void
    {
        try {
            $this->bus->dispatch(new Envelope($requestMessage));
        } catch (ExceptionInterface $exception) {
            $this->logger->error($exception->getMessage());
        }
    }
}
