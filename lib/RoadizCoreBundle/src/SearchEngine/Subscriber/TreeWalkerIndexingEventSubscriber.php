<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine\Subscriber;

use RZ\Roadiz\CoreBundle\Api\TreeWalker\AutoChildrenNodeSourceWalker;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\SolariumFactoryInterface;
use RZ\TreeWalker\WalkerContextInterface;
use RZ\TreeWalker\WalkerInterface;

/**
 * Index sub nodes content into any reachable node-source using AutoChildrenNodeSourceWalker.
 */
final class TreeWalkerIndexingEventSubscriber extends AbstractIndexingSubscriber
{
    public function __construct(
        private readonly WalkerContextInterface $walkerContext,
        private readonly SolariumFactoryInterface $solariumFactory,
        private readonly RealmResolverInterface $realmResolver,
        private readonly int $maxLevel = 5,
        private readonly string $defaultLocale = 'en'
    ) {
    }

    /**
     * @inheritDoc
     */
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

        $assoc = $event->getAssociations();

        $blockWalker = AutoChildrenNodeSourceWalker::build(
            $nodeSource,
            $this->walkerContext,
            $this->maxLevel
        );

        // Need a locale field
        $locale = $nodeSource->getTranslation()->getLocale();
        $lang = \Locale::getPrimaryLanguage($locale) ?? $this->defaultLocale;

        try {
            foreach ($blockWalker->getChildren() as $subWalker) {
                $this->walkAndIndex($subWalker, $assoc, $lang);
            }
        } catch (\Exception $e) {
        }

        $event->setAssociations($assoc);
    }

    /**
     * @param WalkerInterface $walker
     * @param array $assoc
     * @param string $locale
     * Children gated by a realm hiding content (deny or hide_blocks) are not aggregated,
     * nor their own children. This only matters for public node-sources: the document of a
     * gated one is stripped to its title (see NodeSourceSearchRealmFilterSubscriber).
     *
     * @throws \Exception
     */
    protected function walkAndIndex(WalkerInterface $walker, array &$assoc, string $locale): void
    {
        $item = $walker->getItem();
        if ($item instanceof NodesSources) {
            if ($this->isGatedByRealm($item)) {
                return;
            }
            $solarium = $this->solariumFactory->createWithNodesSources($item);
            // Fetch all fields array association AS sub-resources (i.e. do not index their title, and relationships)
            $childAssoc = $solarium->getFieldsAssoc(true);
            $assoc['collection_txt'] = array_filter(array_merge(
                $assoc['collection_txt'],
                $childAssoc['collection_txt']
            ));
            $assoc['collection_txt_' . $locale] = $this->flattenTextCollection($assoc['collection_txt']);
        }
        if ($walker->count() > 0) {
            foreach ($walker->getChildren() as $subWalker) {
                $this->walkAndIndex($subWalker, $assoc, $locale);
            }
        }
    }

    private function isGatedByRealm(NodesSources $nodeSource): bool
    {
        foreach ($this->realmResolver->getRealms($nodeSource->getNode()) as $realm) {
            if (RealmInterface::BEHAVIOUR_NONE !== $realm->getBehaviour()) {
                return true;
            }
        }

        return false;
    }
}
