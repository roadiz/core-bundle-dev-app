<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\SolrBundle\ClientRegistryInterface;
use RZ\Roadiz\SolrBundle\Command\SolrReindexCommand;
use RZ\Roadiz\SolrBundle\Indexer\Indexer;
use RZ\Roadiz\SolrBundle\Indexer\IndexerFactoryInterface;
use RZ\Roadiz\SolrBundle\SolrFullReindexer;
use Solarium\Client;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Stopwatch\Stopwatch;

final class SolrReindexCommandTest extends TestCase
{
    public function testFailureExitCodeWhenAnotherReindexIsRunning(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $running = $lockFactory->createLock(SolrFullReindexer::LOCK);
        self::assertTrue($running->acquire());
        $tester = $this->tester(new SolrReindexCommand(...$this->arguments($lockFactory)));

        self::assertSame(1, $tester->run(['command' => 'solr:reindex'], ['interactive' => false]));
        self::assertStringContainsString('Another full reindex is running', $tester->getDisplay());
        $running->release();
        self::assertSame(0, $tester->run(['command' => 'solr:reindex'], ['interactive' => false]));
    }

    /**
     * Bundles override executeForAll() with its 2.7 signature: a change is a fatal error in every command.
     */
    public function testSubclassWithThe27Signature(): void
    {
        $command = new class(...$this->arguments(new LockFactory(new InMemoryStore()))) extends SolrReindexCommand {
            public bool $executed = false;

            #[\Override]
            protected function executeForAll(Stopwatch $stopwatch): void
            {
                $this->executed = true;
            }
        };

        self::assertSame(0, $this->tester($command)->run(['command' => 'solr:reindex'], ['interactive' => false]));
        self::assertTrue($command->executed);
    }

    /**
     * @return array{IndexerFactoryInterface, ClientRegistryInterface, string, SolrFullReindexer}
     */
    private function arguments(LockFactory $lockFactory): array
    {
        $indexerFactory = $this->createStub(IndexerFactoryInterface::class);
        $indexerFactory->method('getIndexerFor')->willReturn($this->createStub(Indexer::class));
        $clientRegistry = $this->createStub(ClientRegistryInterface::class);
        $clientRegistry->method('getClient')->willReturn($this->createStub(Client::class));

        return [$indexerFactory, $clientRegistry, 'solr:reindex', new SolrFullReindexer($indexerFactory, $lockFactory, new NullLogger())];
    }

    private function tester(SolrReindexCommand $command): ApplicationTester
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($command);

        return new ApplicationTester($application);
    }
}
