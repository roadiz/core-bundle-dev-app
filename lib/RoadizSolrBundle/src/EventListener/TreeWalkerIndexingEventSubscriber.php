<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\EventListener;

use RZ\Roadiz\CoreBundle\Api\TreeWalker\AutoChildrenNodeSourceWalker;
use RZ\Roadiz\CoreBundle\Api\TreeWalker\NodeSourceWalkerContext;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\SolrBundle\Solarium\SolariumFactoryInterface;
use RZ\TreeWalker\WalkerContextInterface;
use RZ\TreeWalker\WalkerInterface;

/**
 * Index sub nodes content into any reachable node-source using AutoChildrenNodeSourceWalker.
 *
 * Search filter queries leave out a document for users not granted one of its DENY realms
 * (see NodeSourceSearchRealmFilterSubscriber), but HIDE_BLOCKS realms only filter blocks.
 * So a child is aggregated only when each of its realms hiding content is a DENY realm of
 * the indexed node-source (blocks inherit their page realms), and a node-source in a
 * HIDE_BLOCKS realm aggregates nothing. When a node realms change, SolariumSubscriber
 * reindexes its ancestors so their documents follow.
 * Search filter queries only know the publication dates of the indexed node-source, not those of the children it
 * aggregates: a child with an end date is never aggregated, nor its own children, and a child to be published is
 * aggregated by the first indexing following its publication.
 * These rules are applied here, not by the walker: it walks children whatever the realms of
 * the user running the indexing (anonymous in workers), so the document does not depend on it.
 */
final class TreeWalkerIndexingEventSubscriber extends AbstractIndexingSubscriber
{
    public function __construct(
        private readonly WalkerContextInterface $walkerContext,
        private readonly SolariumFactoryInterface $solariumFactory,
        private readonly RealmResolverInterface $realmResolver,
        private readonly int $maxLevel = 5,
        private readonly string $defaultLocale = 'en',
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodesSourcesIndexingEvent::class => ['onIndexing', -99],
        ];
    }

    public function onIndexing(NodesSourcesIndexingEvent $event): void
    {
        $nodeSource = $event->getNodeSource();
        if (!$nodeSource->isReachable() || $event->isSubResource()) {
            return;
        }
        $denyRealmIds = [];
        foreach ($this->getProtectingRealms($nodeSource) as $realm) {
            if (RealmInterface::BEHAVIOUR_DENY !== $realm->getBehaviour()) {
                return;
            }
            $denyRealmIds[] = $realm->getId();
        }

        $assoc = $event->getAssociations();

        $blockWalker = AutoChildrenNodeSourceWalker::build(
            $nodeSource,
            $this->walkerContext instanceof NodeSourceWalkerContext ? $this->walkerContext->withoutRealmFilter() : $this->walkerContext,
            $this->maxLevel
        );

        // Need a locale field
        $locale = $nodeSource->getTranslation()->getLocale();
        $lang = \Locale::getPrimaryLanguage($locale) ?? $this->defaultLocale;

        try {
            foreach ($blockWalker->getChildren() as $subWalker) {
                $this->walkAndIndex($subWalker, $assoc, $lang, $denyRealmIds);
            }
        } catch (\Exception) {
        }

        $event->setAssociations($assoc);
    }

    /**
     * @param array<mixed> $denyRealmIds ids of the DENY realms of the indexed node-source
     *
     * @throws \Exception
     */
    protected function walkAndIndex(WalkerInterface $walker, array &$assoc, string $locale, array $denyRealmIds = []): void
    {
        $item = $walker->getItem();
        if ($item instanceof NodesSources) {
            if (null !== $item->getUnpublishedAt() || !$item->isPublished()) {
                return;
            }
            foreach ($this->getProtectingRealms($item) as $realm) {
                // Children gated by another realm, and their own children, are left out.
                if (!\in_array($realm->getId(), $denyRealmIds, true)) {
                    return;
                }
            }
            $solarium = $this->solariumFactory->createWithNodesSources($item);
            // Fetch all fields array association AS sub-resources (i.e. do not index their title, and relationships)
            $childAssoc = $solarium->getFieldsAssoc(true);
            $assoc['collection_txt'] = array_filter(array_merge(
                $assoc['collection_txt'],
                $childAssoc['collection_txt']
            ));
            $assoc['collection_txt_'.$locale] = $this->flattenTextCollection($assoc['collection_txt']);
        }
        if ($walker->count() > 0) {
            foreach ($walker->getChildren() as $subWalker) {
                $this->walkAndIndex($subWalker, $assoc, $locale, $denyRealmIds);
            }
        }
    }

    /**
     * @return array<RealmInterface> realms hiding content (deny or hide_blocks), inherited ones included
     */
    private function getProtectingRealms(NodesSources $nodeSource): array
    {
        if (!$this->realmResolver->hasRealms()) {
            return [];
        }

        return array_filter(
            $this->realmResolver->getRealms($nodeSource->getNode()),
            fn (RealmInterface $realm) => RealmInterface::BEHAVIOUR_NONE !== $realm->getBehaviour()
        );
    }
}
