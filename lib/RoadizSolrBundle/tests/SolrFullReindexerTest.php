<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\SolrBundle\Indexer\Indexer;
use RZ\Roadiz\SolrBundle\Indexer\IndexerFactoryInterface;
use RZ\Roadiz\SolrBundle\Indexer\ReindexedEntitiesProviderInterface;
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

    public function testDeclaredEntitiesAreReindexed(): void
    {
        $calls = [];
        $this->reindexer($this->createStub(Indexer::class), new LockFactory(new InMemoryStore()), [
            $this->provider([Tag::class, Folder::class]),
            $this->provider([Tag::class]),
        ], $calls)->reindex();

        self::assertSame([Document::class, NodesSources::class, Tag::class, Folder::class], $calls);
    }

    public function testIndexIsKeptWhenADeclaredEntityHasNoIndexer(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $indexer = $this->createMock(Indexer::class);
        $indexer->expects(self::never())->method('emptySolr');
        $indexerFactory = $this->createStub(IndexerFactoryInterface::class);
        $indexerFactory->method('getIndexerFor')->willReturnCallback(
            static fn (string $class): Indexer => Tag::class === $class ? throw new \LogicException('No indexer.') : $indexer
        );

        try {
            (new SolrFullReindexer($indexerFactory, $lockFactory, new NullLogger(), [$this->provider([Tag::class])]))->reindex();
            self::fail('The missing indexer must be reported.');
        } catch (\LogicException) {
            self::assertTrue($lockFactory->createLock(SolrFullReindexer::LOCK)->acquire());
        }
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

    /**
     * @param list<class-string> $entities
     */
    private function provider(array $entities): ReindexedEntitiesProviderInterface
    {
        $provider = $this->createStub(ReindexedEntitiesProviderInterface::class);
        $provider->method('getReindexedEntities')->willReturn($entities);

        return $provider;
    }

    /**
     * @param list<ReindexedEntitiesProviderInterface> $providers
     * @param list<string>                             $calls     entities an indexer was asked for
     */
    private function reindexer(Indexer $indexer, LockFactory $lockFactory, array $providers = [], array &$calls = []): SolrFullReindexer
    {
        $indexerFactory = $this->createStub(IndexerFactoryInterface::class);
        $indexerFactory->method('getIndexerFor')->willReturnCallback(static function (string $class) use ($indexer, &$calls): Indexer {
            $calls[] = $class;

            return $indexer;
        });

        return new SolrFullReindexer($indexerFactory, $lockFactory, new NullLogger(), $providers);
    }
}
