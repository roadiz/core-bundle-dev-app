<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Indexer;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Entities a bundle or a project indexes in addition to documents and node-sources. A full reindex empties the whole
 * index: it only rebuilds the entities declared here.
 */
#[AutoconfigureTag('roadiz_solr.reindexed_entities_provider')]
interface ReindexedEntitiesProviderInterface
{
    /**
     * @return iterable<class-string> classes or interfaces supported by IndexerFactoryInterface::getIndexerFor()
     */
    public function getReindexedEntities(): iterable;
}
