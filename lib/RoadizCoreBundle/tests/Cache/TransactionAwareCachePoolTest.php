<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Cache\TransactionAwareCachePool;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * While a TransactionRunner::run() has uncommitted writes, the shared pool is neither read nor written; it serves
 * again once the outermost run ends, committed, rolled back or abandoned.
 */
final class TransactionAwareCachePoolTest extends TestCase
{
    private ArrayAdapter $shared;
    private DeferredEffects $effects;
    private TransactionAwareCachePool $pool;

    #[\Override]
    protected function setUp(): void
    {
        $this->shared = new ArrayAdapter();
        $this->effects = new DeferredEffects();
        $this->pool = new TransactionAwareCachePool($this->shared, $this->effects);
        $this->shared->save($this->shared->getItem('key')->set('committed'));
    }

    public function testPendingInvalidationBypassesThePoolUntilTheCommit(): void
    {
        $this->effects->begin();
        self::assertSame('committed', $this->pool->getItem('key')->get(), 'No write yet: the pool is read.');

        $this->effects->afterCommit(fn () => $this->shared->deleteItem('key'), 'key');
        self::assertTrue($this->effects->hasUncommittedWrites());
        self::assertTrue($this->shared->hasItem('key'), 'Stale until the commit…');
        self::assertFalse($this->pool->getItem('key')->isHit(), '…but not read.');
        self::assertFalse($this->pool->hasItem('key'));
        foreach ($this->pool->getItems(['key']) as $item) {
            self::assertFalse($item->isHit());
        }

        $this->pool->save($this->pool->getItem('key')->set('uncommitted'));
        $this->pool->saveDeferred($this->pool->getItem('other')->set('uncommitted'));
        $this->pool->commit();
        self::assertSame('committed', $this->shared->getItem('key')->get(), 'Nothing written to the pool.');
        self::assertFalse($this->shared->hasItem('other'));

        $this->effects->commit();
        $this->effects->drain();
        self::assertFalse($this->effects->hasUncommittedWrites());
        self::assertFalse($this->shared->hasItem('key'), 'Purged after the commit.');
        $this->pool->save($this->pool->getItem('key')->set('fresh'));
        self::assertSame('fresh', $this->pool->getItem('key')->get());
    }

    public function testRollbackRestoresThePool(): void
    {
        $this->effects->begin();
        $this->effects->afterCommit(fn () => $this->shared->deleteItem('key'), 'key');
        $this->pool->save($this->pool->getItem('key')->set('uncommitted'));
        $this->effects->rollback();
        $this->effects->drain();

        self::assertFalse($this->effects->hasUncommittedWrites());
        self::assertSame('committed', $this->pool->getItem('key')->get());
    }

    public function testFlushInsideARunBypassesThePool(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        // Outside a run, a flush in a foreign transaction keeps the former behaviour.
        $this->effects->postFlush(new PostFlushEventArgs($entityManager));
        self::assertTrue($this->pool->getItem('key')->isHit());

        $this->effects->begin();
        $this->effects->postFlush(new PostFlushEventArgs($entityManager));
        self::assertFalse($this->pool->getItem('key')->isHit());
        $this->effects->abandon(new \RuntimeException('Commit failed.'));
        self::assertTrue($this->pool->getItem('key')->isHit());
    }

    public function testOnlyTheOutermostRunEndsTheBypass(): void
    {
        $this->effects->begin();
        $this->effects->begin();
        $this->effects->afterCommit(fn () => null);
        $this->effects->commit();
        self::assertFalse($this->pool->getItem('key')->isHit(), 'Still uncommitted: the outer run is open.');
        $this->effects->begin();
        $this->effects->rollback();
        self::assertFalse($this->pool->getItem('key')->isHit());
        $this->effects->commit();
        self::assertTrue($this->pool->getItem('key')->isHit());

        // A worker reset drops a run left open.
        $this->effects->begin();
        $this->effects->afterCommit(fn () => null);
        $this->effects->reset();
        self::assertTrue($this->pool->getItem('key')->isHit());
    }

    public function testDeletionsAlwaysReachThePool(): void
    {
        $this->effects->begin();
        $this->effects->afterCommit(fn () => null);
        $this->pool->deleteItem('key');
        self::assertFalse($this->shared->hasItem('key'));
        $this->effects->rollback();
    }

    public function testWrapKeepsATagAwarePoolTagAware(): void
    {
        self::assertNotInstanceOf(TagAwareCacheInterface::class, TransactionAwareCachePool::wrap($this->shared, $this->effects));

        $shared = new TagAwareAdapter(new ArrayAdapter());
        $pool = TransactionAwareCachePool::wrap($shared, $this->effects);
        self::assertInstanceOf(TagAwareAdapterInterface::class, $pool);
        self::assertInstanceOf(TagAwareCacheInterface::class, $pool);

        $item = $pool->getItem('key');
        self::assertInstanceOf(ItemInterface::class, $item);
        $pool->save($item->set('committed')->tag('node_1'));
        self::assertSame('committed', $pool->get('key', fn () => 'computed'));

        $this->effects->begin();
        $this->effects->afterCommit(fn () => null);
        $bypassed = $pool->getItem('key');
        self::assertInstanceOf(ItemInterface::class, $bypassed);
        $bypassed->tag('node_1'); // Still taggable while bypassed.
        self::assertSame('computed', $pool->get('key', function (ItemInterface $item): string {
            $item->tag('node_1');

            return 'computed';
        }));
        self::assertSame('committed', $shared->getItem('key')->get(), 'get() writes nothing either.');
        self::assertTrue($pool->invalidateTags(['node_1']), 'Tag invalidations always reach the pool.');
        self::assertFalse($shared->hasItem('key'));
        $this->effects->rollback();
    }
}
