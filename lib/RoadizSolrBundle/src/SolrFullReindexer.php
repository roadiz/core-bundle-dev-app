<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\SolrBundle\Indexer\CliAwareIndexer;
use RZ\Roadiz\SolrBundle\Indexer\IndexerFactoryInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Empties the Solr index, then reindexes every document and node-source: `solr:reindex` without option, and the
 * SolrFullReindexMessage queued by `POST /api/admin/solr/reindex`.
 *
 * Two full reindexes never run at once: each holds the `solr-full-reindex` lock, and one finding it taken is skipped
 * without emptying the index. The lock is only shared between hosts with a shared `LOCK_DSN` store (Redis…).
 */
final readonly class SolrFullReindexer
{
    public const string LOCK = 'solr-full-reindex';
    // ponytail: fixed TTL, no refresh (the indexers expose no batch hook): a crashed reindex blocks the next ones for
    // at most 3 hours on an expiring store. Refresh the lock from the indexers if reindexes ever take longer.
    private const float LOCK_TTL = 10800.0;

    public function __construct(
        private IndexerFactoryInterface $indexerFactory,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false when another full reindex holds the lock: nothing was done
     */
    public function reindex(?SymfonyStyle $io = null): bool
    {
        $lock = $this->lockFactory->createLock(self::LOCK, self::LOCK_TTL);
        if (!$lock->acquire()) {
            $this->logger->warning('Solr full reindex skipped: another one is running.');

            return false;
        }

        try {
            $documentIndexer = $this->indexerFactory->getIndexerFor(Document::class);
            if ($documentIndexer instanceof CliAwareIndexer) {
                $documentIndexer->setIo($io);
            }
            $nodesSourcesIndexer = $this->indexerFactory->getIndexerFor(NodesSources::class);
            if ($nodesSourcesIndexer instanceof CliAwareIndexer) {
                $nodesSourcesIndexer->setIo($io);
            }
            $nodesSourcesIndexer->emptySolr();
            $documentIndexer->reindexAll();
            $nodesSourcesIndexer->reindexAll();
        } finally {
            $lock->release();
        }

        return true;
    }
}
