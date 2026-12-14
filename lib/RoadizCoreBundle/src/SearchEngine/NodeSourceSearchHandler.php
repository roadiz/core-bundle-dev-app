<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine;

use Doctrine\Common\Collections\Collection;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\Event\NodeSourceSearchQueryEvent;

class NodeSourceSearchHandler extends AbstractSearchHandler implements NodeSourceSearchHandlerInterface
{
    protected bool $boostByPublicationDate = false;
    protected bool $boostByUpdateDate = false;
    protected bool $boostByCreationDate = false;

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = false;
    }

    protected function nativeSearch(
        string $q,
        array $args = [],
        int $rows = 20,
        bool $searchTags = false,
        int $page = 1,
    ): ?array {
        if (empty($q)) {
            return null;
        }
        $query = $this->createSolrQuery($args, $rows, $page);
        $queryTxt = $this->buildQuery($q, $args, $searchTags);

        if ($this->boostByPublicationDate) {
            $boost = '{!boost b=recip(ms(NOW,published_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost.$queryTxt;
        }
        if ($this->boostByUpdateDate) {
            $boost = '{!boost b=recip(ms(NOW,updated_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost.$queryTxt;
        }
        if ($this->boostByCreationDate) {
            $boost = '{!boost b=recip(ms(NOW,created_at_dt),3.16e-11,1,1)}';
            $queryTxt = $boost.$queryTxt;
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
            'fq' => $args['fq'] ?? [],
            'params' => $query->getParams(),
        ]);

        /** @var NodeSourceSearchQueryEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new NodeSourceSearchQueryEvent($query, $args)
        );
        $query = $event->getQuery();

        $solrRequest = $this->getSolr()->execute($query);

        return $solrRequest->getData();
    }

    /**
     * Node-sources gated by a realm stay indexed by their title (see
     * NodeSourceSearchRealmFilterSubscriber), which also leaves out the ones gated by a
     * realm the current user is not granted. Documents indexed before their realm ids
     * were (until the next `solr:reindex`) are dropped here, as API collections do:
     * the result count is lowered by the dropped documents, facets are not.
     */
    #[\Override]
    protected function createSearchResultsFromResponse(?array $response): SolrSearchResults
    {
        $docs = $response['response']['docs'] ?? [];
        $repository = $this->em->getRepository(NodesSources::class);
        if (\is_array($docs) && [] !== $docs && $repository instanceof NodesSourcesRepository) {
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
        }

        return parent::createSearchResultsFromResponse($response);
    }

    protected function argFqProcess(array &$args): array
    {
        if (!isset($args['fq'])) {
            $args['fq'] = [];
        }

        $visible = $args['visible'] ?? $args['node.visible'] ?? null;
        if (isset($visible)) {
            $tmp = 'node_visible_b:'.(($visible) ? 'true' : 'false');
            unset($args['visible']);
            unset($args['node.visible']);
            $args['fq'][] = $tmp;
        }

        /*
         * filter by tag or tags
         * `all_tags_slugs_ss` can store all tags, even technical ones, this fields should not user-searchable.
         */
        if (!empty($args['tags'])) {
            if ($args['tags'] instanceof Tag) {
                $args['fq'][] = sprintf('all_tags_slugs_ss:"%s"', $args['tags']->getTagName());
            } elseif (is_array($args['tags'])) {
                foreach ($args['tags'] as $tag) {
                    if ($tag instanceof Tag) {
                        $args['fq'][] = sprintf('all_tags_slugs_ss:"%s"', $tag->getTagName());
                    }
                }
            }
            unset($args['tags']);
        }

        /*
         * Filter by Node type
         */
        $nodeType = $args['nodeType'] ?? $args['nodeTypeName'] ?? $args['node.nodeTypeName'] ?? $args['node.nodeType'] ?? null;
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
                $args['fq'][] = 'node_type_s:('.implode(' OR ', $orQuery).')';
            } elseif ($nodeType instanceof NodeTypeInterface) {
                $args['fq'][] = 'node_type_s:'.$nodeType->getName();
            } else {
                $args['fq'][] = 'node_type_s:'.$nodeType;
            }
            unset($args['nodeType']);
            unset($args['node.nodeType']);
            unset($args['node.nodeTypeName']);
            unset($args['nodeTypeName']);
        }

        /*
         * Filter by parent node
         */
        $parent = $args['parent'] ?? $args['node.parent'] ?? null;
        if (!empty($parent)) {
            if ($parent instanceof Node) {
                $args['fq'][] = 'node_parent_i:'.$parent->getId();
            } elseif (is_string($parent)) {
                $args['fq'][] = 'node_parent_s:'.trim($parent);
            } elseif (is_numeric($parent)) {
                $args['fq'][] = 'node_parent_i:'.(int) $parent;
            }
            unset($args['parent']);
            unset($args['node.parent']);
        }

        /*
         * Handle publication date-time filtering
         */
        if (isset($args['publishedAt'])) {
            $tmp = 'published_at_dt:';
            if (!is_array($args['publishedAt']) && $args['publishedAt'] instanceof \DateTimeInterface) {
                $tmp .= $this->formatDateTimeToUTC($args['publishedAt']);
            } elseif (
                isset($args['publishedAt'][0])
                && 'BETWEEN' === $args['publishedAt'][0]
                && isset($args['publishedAt'][1])
                && $args['publishedAt'][1] instanceof \DateTimeInterface
                && isset($args['publishedAt'][2])
                && $args['publishedAt'][2] instanceof \DateTimeInterface
            ) {
                $tmp .= '['.
                    $this->formatDateTimeToUTC($args['publishedAt'][1]).
                    ' TO '.
                    $this->formatDateTimeToUTC($args['publishedAt'][2]).']';
            } elseif (
                isset($args['publishedAt'][0])
                && '<=' === $args['publishedAt'][0]
                && isset($args['publishedAt'][1])
                && $args['publishedAt'][1] instanceof \DateTimeInterface
            ) {
                $tmp .= '[* TO '.$this->formatDateTimeToUTC($args['publishedAt'][1]).']';
            } elseif (
                isset($args['publishedAt'][0])
                && '>=' === $args['publishedAt'][0]
                && isset($args['publishedAt'][1])
                && $args['publishedAt'][1] instanceof \DateTimeInterface
            ) {
                $tmp .= '['.$this->formatDateTimeToUTC($args['publishedAt'][1]).' TO *]';
            }
            unset($args['publishedAt']);
            $args['fq'][] = $tmp;
        }

        $status = $args['status'] ?? $args['node.status'] ?? null;
        if (isset($status)) {
            $tmp = 'node_status_i:';
            if ($status  instanceof NodeStatus) {
                $tmp .= (string) $status->value;
            } elseif (is_numeric($status)) {
                $tmp .= (string) $status;
            } elseif (is_array($status) && '<=' == $status[0] && $status[1] instanceof NodeStatus) {
                $tmp .= '[* TO '.(string) $status[1]->value.']';
            } elseif (is_array($status) && '>=' == $status[0]->value && $status[1] instanceof NodeStatus) {
                $tmp .= '['.(string) $status[1]->value.' TO *]';
            }
            unset($args['status']);
            unset($args['node.status']);
            $args['fq'][] = $tmp;
        } else {
            $args['fq'][] = 'node_status_i:'.(string) NodeStatus::PUBLISHED->value;
        }

        /*
         * Filter by translation or locale
         */
        if (isset($args['translation']) && $args['translation'] instanceof TranslationInterface) {
            $args['fq'][] = 'locale_s:'.$args['translation']->getLocale();
        }
        if (isset($args['locale']) && is_string($args['locale'])) {
            $args['fq'][] = 'locale_s:'.$args['locale'];
        }

        return $args;
    }

    protected function getDocumentType(): string
    {
        return 'NodesSources';
    }

    public function boostByPublicationDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = true;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = false;

        return $this;
    }

    public function boostByUpdateDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = true;
        $this->boostByCreationDate = false;

        return $this;
    }

    public function boostByCreationDate(): NodeSourceSearchHandler
    {
        $this->boostByPublicationDate = false;
        $this->boostByUpdateDate = false;
        $this->boostByCreationDate = true;

        return $this;
    }
}
