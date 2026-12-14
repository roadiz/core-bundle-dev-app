<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine\Subscriber;

use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Every node-source document holds the ids of the realms of its node (inherited ones
 * included) in `node_realm_ids_is`, so that NodeSourceSearchHandler can leave out the
 * documents gated by a realm the current user is not granted.
 *
 * Node-sources in a realm hiding content (deny or hide_blocks) stay searchable,
 * but only by their title: every other text field is stripped before indexing,
 * so protected content never reaches Solr nor its highlighting. Other fields (tags,
 * typed node-type fields) are kept for filters and facets: the realm filter queries
 * leave them out of searches for users the realm does not grant.
 */
final class NodeSourceSearchRealmFilterSubscriber implements EventSubscriberInterface
{
    public const REALM_IDS_FIELD = 'node_realm_ids_is';

    public function __construct(
        private readonly RealmResolverInterface $realmResolver,
    ) {
    }

    public function onIndexing(NodesSourcesIndexingEvent $event): void
    {
        if ($event->isSubResource()) {
            return;
        }

        $realms = $this->realmResolver->getRealms($event->getNodeSource()->getNode());
        $assoc = $event->getAssociations();
        $assoc[self::REALM_IDS_FIELD] = array_values(array_map(fn (RealmInterface $realm) => $realm->getId(), $realms));

        $protectedRealms = array_filter(
            $realms,
            fn (RealmInterface $realm) => RealmInterface::BEHAVIOUR_NONE !== $realm->getBehaviour()
        );
        if ([] !== $protectedRealms) {
            $assoc = array_filter(
                $assoc,
                fn (string $key) => str_starts_with($key, 'title') || !preg_match('/(_txt(_[a-z]+)?|_t)$/', $key),
                ARRAY_FILTER_USE_KEY
            );
            $title = $assoc['title'] ?? '';
            $lang = \Locale::getPrimaryLanguage($event->getNodeSource()->getTranslation()->getLocale());
            $assoc['collection_txt'] = [$title];
            $assoc['collection_txt_' . $lang] = $title;
        }

        $event->setAssociations($assoc);
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // After every other indexing subscriber, TreeWalker blocks included (-99)
            NodesSourcesIndexingEvent::class => ['onIndexing', -1000],
        ];
    }
}
