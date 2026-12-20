<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\SolrBundle\Indexer\Indexer;
use RZ\Roadiz\SolrBundle\Indexer\IndexerFactoryInterface;
use RZ\Roadiz\SolrBundle\SolrFullReindexer;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class SolrFullReindexerTest extends TestCase
{
    public function testReindexEmptiesThenRebuildsAndReleasesTheLock(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $indexer = $this->createMock(Indexer::class);
        $indexer->expects(self::once())->method('emptySolr');
        $indexer->expects(self::exactly(2))->method('reindexAll');

        self::assertTrue($this->reindexer($indexer, $lockFactory)->reindex());
        self::assertTrue($lockFactory->createLock(SolrFullReindexer::LOCK)->acquire());
    }

    public function testReindexIsSkippedWhileAnotherOneHoldsTheLock(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $running = $lockFactory->createLock(SolrFullReindexer::LOCK);
        self::assertTrue($running->acquire());
        $indexer = $this->createMock(Indexer::class);
        $indexer->expects(self::never())->method('emptySolr');
        $indexer->expects(self::never())->method('reindexAll');

        self::assertFalse($this->reindexer($indexer, $lockFactory)->reindex());
        self::assertTrue($running->isAcquired());
    }

    private function reindexer(Indexer $indexer, LockFactory $lockFactory): SolrFullReindexer
    {
        $indexerFactory = $this->createStub(IndexerFactoryInterface::class);
        $indexerFactory->method('getIndexerFor')->willReturn($indexer);

        return new SolrFullReindexer($indexerFactory, $lockFactory, new NullLogger());
    }
}
