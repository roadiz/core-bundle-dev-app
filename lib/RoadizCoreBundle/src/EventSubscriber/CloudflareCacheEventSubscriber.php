<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Cache\CloudflareProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final readonly class CloudflareCacheEventSubscriber implements EventSubscriberInterface
{
    /** Cloudflare accepts this number of URLs by request. */
    private const int MAX_FILES = 30;
    /** Fewer than for reverse proxies: page URLs are generated during the request which saves the shared block. */
    private const int MAX_PLACEMENTS = 100;

    public function __construct(
        private MessageBusInterface $bus,
        private ReverseProxyCacheLocator $reverseProxyCacheLocator,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
        private ?DeferredEffects $deferredEffects = null,
        private ?SharedBlockResolver $sharedBlockResolver = null,
        private int $maxPlacements = self::MAX_PLACEMENTS,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            CachePurgeRequestEvent::class => ['onBanRequest', 3],
            NodesSourcesUpdatedEvent::class => ['onPurgeRequest', 3],
        ];
    }

    private function supportConfig(): bool
    {
        return null !== $this->reverseProxyCacheLocator->getCloudflareProxyCache()
           && (
               null !== $this->reverseProxyCacheLocator->getCloudflareProxyCache()->getBearer()
               || null !== $this->reverseProxyCacheLocator->getCloudflareProxyCache()->getEmail()
           );
    }

    public function onBanRequest(CachePurgeRequestEvent $event): void
    {
        if (!$this->supportConfig()) {
            return;
        }
        try {
            $request = $this->createBanRequest();
            $this->sendRequest($request);
            $event->addMessage(
                'Cloudflare cache cleared.',
                self::class,
                'Cloudflare proxy cache'
            );
        } catch (HttpExceptionInterface $e) {
            $data = \json_decode($e->getResponse()->getContent(false), true);
            $event->addError(
                $data['errors'][0]['message'] ?? $e->getMessage(),
                self::class,
                'Cloudflare proxy cache'
            );
        } catch (ExceptionInterface $e) {
            $event->addError(
                $e->getMessage(),
                self::class,
                'Cloudflare proxy cache'
            );
        }
    }

    public function onPurgeRequest(NodesSourcesUpdatedEvent $event): void
    {
        if (!$this->supportConfig()) {
            return;
        }

        $this->purgeSharedBlockPages($event->getNodeSource());

        try {
            $nodeSource = $event->getNodeSource()->getFirstReachableParent();
            if (null === $nodeSource) {
                return;
            }

            $url = $this->generateUrl($nodeSource);
            $purgeRequest = $this->createPurgeRequest([$url]);
            // The URL is the one known now; the purge waits for the changes to be committed.
            if (null === $this->deferredEffects) {
                $this->sendRequest($purgeRequest);
            } else {
                $this->deferredEffects->defer(fn () => $this->sendRequest($purgeRequest), 'cloudflare_purge:'.$url, httpPurge: true);
            }
        } catch (ExceptionInterface) {
            // do nothing
        }
    }

    /**
     * Pages showing the node-source through placements of a shared block, looked up once its changes are committed.
     * Everything is purged when there are too many of them.
     */
    private function purgeSharedBlockPages(NodesSources $nodeSource): void
    {
        $resolver = $this->sharedBlockResolver;
        if (null === $resolver || [] === $resolver->getPlacementFields()) {
            return;
        }
        $nodeId = (int) $nodeSource->getNode()->getId();
        $translation = $nodeSource->getTranslation();
        $purge = function () use ($resolver, $nodeId, $translation): void {
            $pages = $resolver->findPagesShowing($nodeId, $translation, $this->maxPlacements);
            if (null === $pages) {
                $this->sendRequest($this->createBanRequest());

                return;
            }
            $urls = array_values(array_unique(array_map($this->generateUrl(...), $pages)));
            foreach (array_chunk($urls, self::MAX_FILES) as $chunk) {
                $this->sendRequest($this->createPurgeRequest($chunk));
            }
        };
        if (null === $this->deferredEffects) {
            $purge();
        } else {
            $this->deferredEffects->defer($purge, 'cloudflare_purge_shared:'.$nodeId.':'.$translation->getLocale(), httpPurge: true);
        }
    }

    private function generateUrl(NodesSources $nodeSource): string
    {
        return $this->urlGenerator->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [
                RouteObjectInterface::ROUTE_OBJECT => $nodeSource,
            ],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    private function getCloudflareCacheProxy(): CloudflareProxyCache
    {
        $proxy = $this->reverseProxyCacheLocator->getCloudflareProxyCache();
        if (null === $proxy) {
            throw new \RuntimeException('Cloudflare cache proxy is not configured');
        }

        return $proxy;
    }

    /**
     * @throws \JsonException
     */
    private function createRequest(array $body): CachePurgeHttpRequestMessage
    {
        $headers = [
            'Content-type' => 'application/json',
        ];
        if (null !== $this->getCloudflareCacheProxy()->getBearer()) {
            $headers['Authorization'] = 'Bearer '.trim($this->getCloudflareCacheProxy()->getBearer());
        } else {
            $headers['X-Auth-Email'] = $this->getCloudflareCacheProxy()->getEmail();
            $headers['X-Auth-Key'] = $this->getCloudflareCacheProxy()->getKey();
        }

        $uri = sprintf(
            'https://api.cloudflare.com/client/%s/zones/%s/purge_cache',
            $this->getCloudflareCacheProxy()->getVersion(),
            $this->getCloudflareCacheProxy()->getZone()
        );
        $body = \json_encode($body, JSON_THROW_ON_ERROR);

        return new CachePurgeHttpRequestMessage(
            'POST',
            $uri,
            [
                'timeout' => $this->getCloudflareCacheProxy()->getTimeout(),
                'headers' => $headers,
                'body' => $body,
            ],
        );
    }

    /**
     * @throws \JsonException
     */
    private function createBanRequest(): CachePurgeHttpRequestMessage
    {
        return $this->createRequest([
            'purge_everything' => true,
        ]);
    }

    /**
     * @param string[] $uris
     *
     * @throws \JsonException
     */
    private function createPurgeRequest(array $uris = []): CachePurgeHttpRequestMessage
    {
        return $this->createRequest([
            'files' => $uris,
        ]);
    }

    private function sendRequest(CachePurgeHttpRequestMessage $requestMessage): void
    {
        try {
            $this->bus->dispatch(new Envelope($requestMessage));
        } catch (MessengerExceptionInterface $exception) {
            $this->logger->error($exception->getMessage());
        }
    }
}
