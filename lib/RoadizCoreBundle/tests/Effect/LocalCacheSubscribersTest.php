<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Effect;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Cache\Clearer\NodesSourcesUrlsCacheClearer;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\CachedNodeOffspringEventSubscriber;
use RZ\Roadiz\CoreBundle\EventSubscriber\NodesSourcesUrlsCacheEventSubscriber;
use RZ\Roadiz\CoreBundle\EventSubscriber\RedirectionCacheSubscriber;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Routing\RedirectionPathResolver;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Local caches are cleared once a TransactionRunner::run() commits, so that a concurrent request does not cache
 * the state being replaced again, and right away outside a run, as before.
 */
final class LocalCacheSubscribersTest extends TestCase
{
    public function testRedirectionCacheIsClearedAfterTheCommit(): void
    {
        $cache = new ArrayAdapter();
        $effects = new DeferredEffects();
        $subscriber = new RedirectionCacheSubscriber($cache, $effects);
        $event = new PostUpdatedRedirectionEvent(new Redirection());

        $this->warm($cache, RedirectionPathResolver::CACHE_KEY);
        $effects->begin();
        $subscriber->clearCache($event);
        self::assertTrue($cache->hasItem(RedirectionPathResolver::CACHE_KEY), 'Not cleared before the commit.');
        $effects->commit();
        $effects->drain();
        self::assertFalse($cache->hasItem(RedirectionPathResolver::CACHE_KEY));

        $this->warm($cache, RedirectionPathResolver::CACHE_KEY);
        $effects->begin();
        $subscriber->clearCache($event);
        $effects->rollback();
        $effects->drain();
        self::assertTrue($cache->hasItem(RedirectionPathResolver::CACHE_KEY), 'Nothing changed: kept on rollback.');

        $subscriber->clearCache($event);
        self::assertFalse($cache->hasItem(RedirectionPathResolver::CACHE_KEY), 'Cleared right away outside a run.');
    }

    public function testNodesSourcesUrlsCacheIsClearedAfterTheCommit(): void
    {
        $cache = new ArrayAdapter();
        $effects = new DeferredEffects();
        $subscriber = new NodesSourcesUrlsCacheEventSubscriber(new NodesSourcesUrlsCacheClearer($cache), $effects);
        $event = new NodeUpdatedEvent(new Node());

        $this->warm($cache, 'url');
        $effects->begin();
        $subscriber->onPurgeRequest($event);
        self::assertTrue($cache->hasItem('url'), 'Not cleared before the commit.');
        $effects->commit();
        $effects->drain();
        self::assertFalse($cache->hasItem('url'));

        $this->warm($cache, 'url');
        $subscriber->onPurgeRequest($event);
        self::assertFalse($cache->hasItem('url'), 'Cleared right away outside a run.');
    }

    public function testNodeOffspringCacheIsPurgedAfterTheCommit(): void
    {
        $resolver = $this->createMock(CachedNodeOffspringResolverInterface::class);
        $effects = new DeferredEffects();
        $subscriber = new CachedNodeOffspringEventSubscriber($resolver, $effects);
        $node = new Node();

        $resolver->expects(self::once())->method('purgeOffspringCache')->with($node);
        $effects->begin();
        $subscriber->invalidateNodeOffspringCache(new NodeUpdatedEvent($node));
        $subscriber->invalidateNodeOffspringCache(new NodeUpdatedEvent($node));
        $effects->commit();
        $effects->drain();
    }

    private function warm(ArrayAdapter $cache, string $key): void
    {
        $cache->save($cache->getItem($key)->set('cached'));
    }
}
