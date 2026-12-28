<?php

declare(strict_types=1);

namespace App\Tests;

use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Routing\RedirectionPathResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An event dispatched inside TransactionRunner::run() clears the local redirections cache only once the
 * transaction is committed, and right away outside a run.
 */
final class LocalCacheAfterCommitTest extends KernelTestCase
{
    public function testRedirectionsCacheIsClearedAfterTheCommit(): void
    {
        self::bootKernel();
        $cache = static::getContainer()->get(CacheItemPoolInterface::class);
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $cache->save($cache->getItem(RedirectionPathResolver::CACHE_KEY)->set(['/old' => '/new']));

        $seen = static::getContainer()->get(TransactionRunner::class)->run(function () use ($cache, $dispatcher): bool {
            $dispatcher->dispatch(new PostUpdatedRedirectionEvent(new Redirection()));

            return $cache->hasItem(RedirectionPathResolver::CACHE_KEY);
        });

        self::assertTrue($seen, 'The cache must not be cleared before the commit.');
        self::assertFalse($cache->hasItem(RedirectionPathResolver::CACHE_KEY));

        $cache->save($cache->getItem(RedirectionPathResolver::CACHE_KEY)->set(['/old' => '/new']));
        $dispatcher->dispatch(new PostUpdatedRedirectionEvent(new Redirection()));
        self::assertFalse($cache->hasItem(RedirectionPathResolver::CACHE_KEY), 'Cleared right away outside a run.');
    }
}
