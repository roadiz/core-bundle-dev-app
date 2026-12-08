<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Indexer;

use Solarium\Exception\HttpException;

/**
 * Removes the documents of a deleted translation, by locale: its node-sources and document translations.
 *
 * Nothing is indexed per translation: index() and reindexAll() do nothing.
 */
final class TranslationIndexer extends AbstractIndexer
{
    #[\Override]
    public function reindexAll(): void
    {
    }

    #[\Override]
    public function index(mixed $id): void
    {
    }

    /**
     * @param mixed $id the locale of the deleted translation
     */
    #[\Override]
    public function delete(mixed $id): void
    {
        if (!\is_string($id) || '' === $id) {
            return;
        }
        try {
            $update = $this->getSolr()->createUpdate();
            $update->addDeleteQuery('locale_s:'.$update->getHelper()->escapePhrase($id));
            $update->addCommit(false, true, true);
            $this->getSolr()->update($update);
        } catch (HttpException $exception) {
            $this->searchEngineLogger->error($exception->getMessage());
        }
    }
}
