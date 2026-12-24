<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\SolrBundle\Indexer\CliAwareIndexer;
use RZ\Roadiz\SolrBundle\Indexer\IndexerFactoryInterface;
use RZ\Roadiz\SolrBundle\Indexer\ReindexedEntitiesProviderInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Lock\LockFactory;

/**
 * Empties the Solr index, then reindexes every document, node-source and entity declared by a
 * ReindexedEntitiesProviderInterface: `solr:reindex` without option, and the SolrFullReindexMessage queued by `POST /api/admin/solr/reindex`.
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

    /**
     * @param iterable<ReindexedEntitiesProviderInterface> $entitiesProviders
     */
    public function __construct(
        private IndexerFactoryInterface $indexerFactory,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
        #[AutowireIterator('roadiz_solr.reindexed_entities_provider')]
        private iterable $entitiesProviders = [],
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
            // Every indexer is resolved before the index is emptied: a wrong declaration leaves it untouched.
            $indexers = [];
            foreach ($this->getEntities() as $entity) {
                $indexers[$entity] ??= $this->indexerFactory->getIndexerFor($entity);
                if ($indexers[$entity] instanceof CliAwareIndexer) {
                    $indexers[$entity]->setIo($io);
                }
            }
            $indexers[NodesSources::class]->emptySolr();
            foreach ($indexers as $indexer) {
                $indexer->reindexAll();
            }
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * @return iterable<class-string>
     */
    private function getEntities(): iterable
    {
        yield Document::class;
        yield NodesSources::class;
        foreach ($this->entitiesProviders as $provider) {
            yield from $provider->getReindexedEntities();
        }
    }
}
