<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostCreatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostDeletedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\RedirectionEvent;
use RZ\Roadiz\CoreBundle\Routing\RedirectionPathResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class RedirectionCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CacheItemPoolInterface $cacheAdapter,
        private ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            PostCreatedRedirectionEvent::class => 'clearCache',
            PostDeletedRedirectionEvent::class => 'clearCache',
            PostUpdatedRedirectionEvent::class => 'clearCache',
        ];
    }

    public function clearCache(RedirectionEvent $event): void
    {
        $clear = fn () => $this->cacheAdapter->deleteItem(RedirectionPathResolver::CACHE_KEY);
        if (null === $this->deferredEffects) {
            $clear();

            return;
        }
        // After the commit: a concurrent request would otherwise cache the redirections being replaced.
        $this->deferredEffects->afterCommit($clear, RedirectionPathResolver::CACHE_KEY);
    }
}
