<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\EventListener;

use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\SolrBundle\Event\NodeSourceSearchQueryEvent;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Every node-source document holds the ids of the realms of its node (inherited ones
 * included) in `node_realm_ids_is`. Searches leave out the documents gated by a realm
 * the current user is not granted, with the same rules as NodesSourcesRepository:
 * a DENY realm hides the node-source, a HIDE_BLOCKS realm hides blocks (non-reachable
 * node-types). Back-end users are not filtered, preview tokens are.
 *
 * Reachable node-sources in a realm hiding content (deny or hide_blocks) index their
 * own text in full, so granted users find them by their content: the filter queries
 * above leave them out for the others. Their document only aggregates the text of
 * children sharing their DENY realms, never gated blocks text in public pages (see
 * TreeWalkerIndexingEventSubscriber; SolariumSubscriber reindexes ancestors on realm changes).
 *
 * Blocks in such a realm stay searchable only by their title: every other text field
 * is stripped before indexing. Other fields (tags, typed node-type fields) are kept
 * for filters and facets. Fields reserved to realm serialization groups, whatever the
 * realm behaviour, are never indexed (see ReservedFieldResolver).
 */
final readonly class NodeSourceSearchRealmFilterSubscriber implements EventSubscriberInterface
{
    public const string REALM_IDS_FIELD = 'node_realm_ids_is';

    public function __construct(
        private RealmResolverInterface $realmResolver,
        private Security $security,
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

        if ($this->mustStripText($event->getNodeSource()->isReachable(), $realms)) {
            $assoc = array_filter(
                $assoc,
                fn (string $key) => str_starts_with($key, 'title') || !preg_match('/(_txt(_[a-z]+)?|_t)$/', $key),
                ARRAY_FILTER_USE_KEY
            );
            $title = $assoc['title'] ?? '';
            $lang = \Locale::getPrimaryLanguage($event->getNodeSource()->getTranslation()->getLocale());
            $assoc['collection_txt'] = [$title];
            $assoc['collection_txt_'.$lang] = $title;
        }

        $event->setAssociations($assoc);
    }

    /**
     * @param RealmInterface[] $realms
     */
    private function mustStripText(bool $reachable, array $realms): bool
    {
        if ($reachable) {
            return false;
        }
        foreach ($realms as $realm) {
            if (RealmInterface::BEHAVIOUR_NONE !== $realm->getBehaviour()) {
                return true;
            }
        }

        return false;
    }

    public function onSearchQuery(NodeSourceSearchQueryEvent $event): void
    {
        if ($this->security->isGranted('ROLE_BACKEND_USER') && !PreviewUser::isPreviewToken($this->security->getToken())) {
            return;
        }

        $deniedRealmIds = [];
        $hidingBlocksRealmIds = [];
        foreach ($this->realmResolver->getDeniedRealms() as $realm) {
            $id = $realm->getId();
            if (!is_numeric($id)) {
                continue;
            }
            if (RealmInterface::BEHAVIOUR_DENY === $realm->getBehaviour()) {
                $deniedRealmIds[] = (int) $id;
            } elseif (RealmInterface::BEHAVIOUR_HIDE_BLOCKS === $realm->getBehaviour()) {
                $hidingBlocksRealmIds[] = (int) $id;
            }
        }

        if ([] !== $deniedRealmIds) {
            $event->getQuery()->createFilterQuery('realm_deny')->setQuery(
                sprintf('*:* -%s:(%s)', self::REALM_IDS_FIELD, implode(' OR ', $deniedRealmIds))
            );
        }
        if ([] !== $hidingBlocksRealmIds) {
            $event->getQuery()->createFilterQuery('realm_hide_blocks')->setQuery(
                sprintf('*:* -(%s:(%s) AND node_reachable_b:false)', self::REALM_IDS_FIELD, implode(' OR ', $hidingBlocksRealmIds))
            );
        }
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // After every other indexing subscriber, TreeWalker blocks included (-99)
            NodesSourcesIndexingEvent::class => ['onIndexing', -1000],
            NodeSourceSearchQueryEvent::class => 'onSearchQuery',
        ];
    }
}
