<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine;

use Doctrine\Common\Collections\Collection;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\Event\NodeSourceSearchQueryEvent;
use RZ\Roadiz\CoreBundle\SearchEngine\Subscriber\NodeSourceSearchRealmFilterSubscriber;
use Solarium\QueryType\Select\Query\Query;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @package RZ\Roadiz\CoreBundle\SearchEngine
 */
class NodeSourceSearchHandler extends AbstractSearchHandler implements NodeSourceSearchHandlerInterface
{
    protected bool $boostByPublicationDate = false;
    protected bool $boostByUpdateDate = false;
    protected bool $boostByCreationDate = false;
    /**
     * Setter-injected: project handlers extending this one keep their constructor.
     */
    private ?RealmResolverInterface $realmResolver = null;

    #[Required]
    public function setRealmResolver(RealmResolverInterface $realmResolver): void
    {
        $this->realmResolver = $realmResolver;
    }

    public function reset(): void
    {
        parent::reset();
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = false;
    }

    /**
     * @param string  $q
     * @param array   $args
     * @param integer $rows
     * @param bool $searchTags
     * @param int $page
     *
     * @return array|null
     */
    protected function nativeSearch(
        string $q,
        array $args = [],
        int $rows = 20,
        bool $searchTags = false,
        int $page = 1
    ): ?array {
        /*
         * Search results follow realms like API collections, unless the caller is a
         * back-office search passing `ignoreRealms`.
         */
        $ignoreRealms = true === ($args['ignoreRealms'] ?? false);
        unset($args['ignoreRealms']);
        if (empty($q)) {
            return null;
        }
        $query = $this->createSolrQuery($args, $rows, $page);
        if (!$ignoreRealms) {
            $this->addRealmFilterQueries($query);
        }
        $queryTxt = $this->buildQuery($q, $args, $searchTags);

        if ($this->boostByPublicationDate) {
            $boost = '{!boost b=recip(ms(NOW,published_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost . $queryTxt;
        }
        if ($this->boostByUpdateDate) {
            $boost = '{!boost b=recip(ms(NOW,updated_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost . $queryTxt;
        }
        if ($this->boostByCreationDate) {
            $boost = '{!boost b=recip(ms(NOW,created_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost . $queryTxt;
        }

        $query->setQuery($queryTxt);

        /*
         * Only need these fields as Doctrine
         * will do the rest.
         */
        $query->setFields([
            'score',
            'id',
            'document_type_s',
            SolariumNodeSource::IDENTIFIER_KEY,
            'node_name_s',
            'locale_s',
        ]);

        $this->logger->debug('[Solr] Request node-sources search…', [
            'query' => $queryTxt,
            'fq' => $args["fq"] ?? [],
            'params' => $query->getParams(),
        ]);

        /** @var NodeSourceSearchQueryEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new NodeSourceSearchQueryEvent($query, $args)
        );
        $query = $event->getQuery();

        $solrRequest = $this->getSolr()->execute($query);
        $response = $solrRequest->getData();

        return $ignoreRealms ? $response : $this->removeRealmGatedDocuments($response);
    }

    /**
     * Leaves out documents gated by a realm the current user is not granted, with the
     * same rules as NodesSourcesRealmExtension: a DENY realm hides the node-source, a
     * HIDE_BLOCKS realm hides blocks (non-reachable node-types).
     */
    private function addRealmFilterQueries(Query $query): void
    {
        if (null === $this->realmResolver) {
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
        $field = NodeSourceSearchRealmFilterSubscriber::REALM_IDS_FIELD;
        if ([] !== $deniedRealmIds) {
            $query->createFilterQuery('realm_deny')->setQuery(
                sprintf('*:* -%s:(%s)', $field, implode(' OR ', $deniedRealmIds))
            );
        }
        if ([] !== $hidingBlocksRealmIds) {
            $query->createFilterQuery('realm_hide_blocks')->setQuery(
                sprintf('*:* -(%s:(%s) AND node_reachable_b:false)', $field, implode(' OR ', $hidingBlocksRealmIds))
            );
        }
    }

    /**
     * Documents indexed before their realm ids were (until the next `solr:reindex`)
     * are dropped here: the result count is lowered by the dropped documents, facets are not.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function removeRealmGatedDocuments(array $response): array
    {
        $docs = $response['response']['docs'] ?? [];
        $repository = $this->em->getRepository(NodesSources::class);
        if (!\is_array($docs) || [] === $docs || !$repository instanceof NodesSourcesRepository) {
            return $response;
        }
        $readableIds = $repository->findIdsNotDeniedByRealms(
            array_values(array_filter(array_column($docs, SolariumNodeSource::IDENTIFIER_KEY)))
        );
        $readableDocs = array_values(array_filter(
            $docs,
            fn (array $doc) => \in_array((int) ($doc[SolariumNodeSource::IDENTIFIER_KEY] ?? 0), $readableIds, true)
        ));
        $removed = \count($docs) - \count($readableDocs);
        $response['response']['docs'] = $readableDocs;
        if ($removed > 0 && isset($response['response']['numFound'])) {
            $response['response']['numFound'] = max(0, (int) $response['response']['numFound'] - $removed);
        }

        return $response;
    }

    /**
     * @param array $args
     * @return array
     */
    protected function argFqProcess(array &$args): array
    {
        if (!isset($args["fq"])) {
            $args["fq"] = [];
        }

        $visible = $args['visible'] ?? $args['node.visible'] ?? null;
        if (isset($visible)) {
            $tmp = "node_visible_b:" . (($visible) ? 'true' : 'false');
            unset($args['visible']);
            unset($args['node.visible']);
            $args["fq"][] = $tmp;
        }

        /*
         * filter by tag or tags
         * `all_tags_slugs_ss` can store all tags, even technical ones, this fields should not user-searchable.
         */
        if (!empty($args['tags'])) {
            if ($args['tags'] instanceof Tag) {
                $args["fq"][] = sprintf('all_tags_slugs_ss:"%s"', $args['tags']->getTagName());
            } elseif (is_array($args['tags'])) {
                foreach ($args['tags'] as $tag) {
                    if ($tag instanceof Tag) {
                        $args["fq"][] = sprintf('all_tags_slugs_ss:"%s"', $tag->getTagName());
                    }
                }
            }
            unset($args['tags']);
        }

        /*
         * Filter by Node type
         */
        $nodeType = $args['nodeType'] ?? $args['node.nodeType'] ?? null;
        if (!empty($nodeType)) {
            if (is_array($nodeType) || $nodeType instanceof Collection) {
                $orQuery = [];
                foreach ($nodeType as $singleNodeType) {
                    if ($singleNodeType instanceof NodeTypeInterface) {
                        $orQuery[] = $singleNodeType->getName();
                    } elseif (is_string($singleNodeType)) {
                        $orQuery[] = $singleNodeType;
                    }
                }
                $args["fq"][] = "node_type_s:(" . implode(' OR ', $orQuery) . ')';
            } elseif ($nodeType instanceof NodeTypeInterface) {
                $args["fq"][] = "node_type_s:" . $nodeType->getName();
            } else {
                $args["fq"][] = "node_type_s:" . $nodeType;
            }
            unset($args['nodeType']);
            unset($args['node.nodeType']);
        }

        /*
         * Filter by parent node
         */
        $parent = $args['parent'] ?? $args['node.parent'] ?? null;
        if (!empty($parent)) {
            if ($parent instanceof Node) {
                $args["fq"][] = "node_parent_i:" . $parent->getId();
            } elseif (is_string($parent)) {
                $args["fq"][] = "node_parent_s:" . trim($parent);
            } elseif (is_numeric($parent)) {
                $args["fq"][] = "node_parent_i:" . (int) $parent;
            }
            unset($args['parent']);
            unset($args['node.parent']);
        }

        /*
         * Handle publication date-time filtering
         */
        if (isset($args['publishedAt'])) {
            $tmp = "published_at_dt:";
            if (!is_array($args['publishedAt']) && $args['publishedAt'] instanceof \DateTimeInterface) {
                $tmp .= $this->formatDateTimeToUTC($args['publishedAt']);
            } elseif (
                isset($args['publishedAt'][0]) &&
                $args['publishedAt'][0] === "BETWEEN" &&
                isset($args['publishedAt'][1]) &&
                $args['publishedAt'][1] instanceof \DateTimeInterface &&
                isset($args['publishedAt'][2]) &&
                $args['publishedAt'][2] instanceof \DateTimeInterface
            ) {
                $tmp .= "[" .
                    $this->formatDateTimeToUTC($args['publishedAt'][1]) .
                    " TO " .
                    $this->formatDateTimeToUTC($args['publishedAt'][2]) . "]";
            } elseif (
                isset($args['publishedAt'][0]) &&
                $args['publishedAt'][0] === "<=" &&
                isset($args['publishedAt'][1]) &&
                $args['publishedAt'][1] instanceof \DateTimeInterface
            ) {
                $tmp .= "[* TO " . $this->formatDateTimeToUTC($args['publishedAt'][1]) . "]";
            } elseif (
                isset($args['publishedAt'][0]) &&
                $args['publishedAt'][0] === ">=" &&
                isset($args['publishedAt'][1]) &&
                $args['publishedAt'][1] instanceof \DateTimeInterface
            ) {
                $tmp .= "[" . $this->formatDateTimeToUTC($args['publishedAt'][1]) . " TO *]";
            }
            unset($args['publishedAt']);
            $args["fq"][] = $tmp;
        }

        $status = $args['status'] ?? $args['node.status'] ?? null;
        if (isset($status)) {
            $tmp = "node_status_i:";
            if (!is_array($status)) {
                $tmp .= (string) $status;
            } elseif ($status[0] == "<=") {
                $tmp .= "[* TO " . (string) $status[1] . "]";
            } elseif ($status[0] == ">=") {
                $tmp .= "[" . (string) $status[1] . " TO *]";
            }
            unset($args['status']);
            unset($args['node.status']);
            $args["fq"][] = $tmp;
        } else {
            $args["fq"][] = "node_status_i:" . (string) (Node::PUBLISHED);
        }

        /*
         * Filter by translation or locale
         */
        if (isset($args['translation']) && $args['translation'] instanceof TranslationInterface) {
            $args["fq"][] = "locale_s:" . $args['translation']->getLocale();
        }
        if (isset($args['locale']) && is_string($args['locale'])) {
            $args["fq"][] = "locale_s:" . $args['locale'];
        }

        return $args;
    }

    /**
     * @return string
     */
    protected function getDocumentType(): string
    {
        return 'NodesSources';
    }

    /**
     * @return NodeSourceSearchHandler
     */
    public function boostByPublicationDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = true;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = false;

        return $this;
    }

    /**
     * @return NodeSourceSearchHandler
     */
    public function boostByUpdateDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = true;
        $this->boostByCreationDate = false;

        return $this;
    }

    /**
     * @return NodeSourceSearchHandler
     */
    public function boostByCreationDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = true;

        return $this;
    }
}
