<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Cache;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\CachePurgeAssetsRequestEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Clears the application caches on behalf of an actor granted ROLE_ACCESS_DOCTRINE_CACHE_DELETE.
 *
 * clear() dispatches CachePurgeRequestEvent (its subscribers purge OPcache, node-source URLs, reverse proxies and
 * Cloudflare) and empties the Symfony cache pools; clearAssets() dispatches CachePurgeAssetsRequestEvent (document
 * thumbnails). Both are logged.
 */
final readonly class CacheManager
{
    public const string ROLE = 'ROLE_ACCESS_DOCTRINE_CACHE_DELETE';

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private EventDispatcherInterface $eventDispatcher,
        #[Autowire(service: 'cache.global_clearer')]
        private CacheClearerInterface $cacheClearer,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not clear the caches
     */
    public function check(Actor $actor): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, self::ROLE);

        return new CheckResult();
    }

    /**
     * @return CachePurgeRequestEvent the purge request, holding the messages and errors of its subscribers
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not clear the caches
     */
    public function clear(Actor $actor): CachePurgeRequestEvent
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor);

        $event = $this->eventDispatcher->dispatch(new CachePurgeRequestEvent());
        $this->cacheClearer->clear('');

        $this->logger->info($this->translator->trans('cache.deleted'), $this->context($actor));
        foreach ($event->getErrors() as $error) {
            $this->logger->error(sprintf('Could not clear cache: %s', $error['description'] ?? $error['message']), $this->context($actor));
        }

        return $event;
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not clear the caches
     */
    public function clearAssets(Actor $actor): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor);

        $this->eventDispatcher->dispatch(new CachePurgeAssetsRequestEvent());
        $this->logger->info($this->translator->trans('cache.assets.deleted'), $this->context($actor));
    }

    /**
     * @return array<string, string>
     */
    private function context(Actor $actor): array
    {
        return $actor->isSystem() ? ['username' => 'system'] : [];
    }
}
