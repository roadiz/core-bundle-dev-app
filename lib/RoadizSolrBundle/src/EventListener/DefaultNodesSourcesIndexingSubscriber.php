<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\EventListener;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\SolrBundle\ReservedFieldResolver;
use RZ\Roadiz\SolrBundle\Solarium\AbstractSolarium;
use RZ\Roadiz\SolrBundle\Solarium\SolariumNodeSource;

final class DefaultNodesSourcesIndexingSubscriber extends AbstractIndexingSubscriber
{
    public function __construct(
        private readonly NodeTypes $nodeTypesBag,
        private readonly ReservedFieldResolver $reservedFieldResolver,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodesSourcesIndexingEvent::class => ['onIndexing', 1000],
        ];
    }

    public function onIndexing(NodesSourcesIndexingEvent $event): void
    {
        $nodeSource = $event->getNodeSource();
        $subResource = $event->isSubResource();
        $assoc = $event->getAssociations();
        $collection = [];
        $node = $nodeSource->getNode();
        $nodeType = $this->nodeTypesBag->get($node->getNodeTypeName());
        if (null === $nodeType) {
            throw new \RuntimeException('Cannot create node from invalid NodeType.');
        }
        $fields = $nodeType->getFields()->filter(fn (NodeTypeField $field) => !$this->reservedFieldResolver->isReserved($field));

        // Need a documentType field
        $assoc[AbstractSolarium::TYPE_DISCRIMINATOR] = SolariumNodeSource::DOCUMENT_TYPE;
        // Need a nodeSourceId field
        $assoc[SolariumNodeSource::IDENTIFIER_KEY] = $nodeSource->getId();

        // Need a locale field
        $locale = $nodeSource->getTranslation()->getLocale();
        $lang = \Locale::getPrimaryLanguage($locale);
        $assoc['locale_s'] = $locale;

        /*
         * Index resource title
         */
        $title = $event->getSolariumDocument()->cleanTextContent($nodeSource->getTitle(), false);
        $assoc['title'] = $title;
        $assoc['title_txt_'.$lang] = $title;
        // A sub-resource title is aggregated into its parent text as well.
        if ($this->canIndexTitleInCollection($nodeSource)) {
            $collection[] = $title;
        }

        /*
         * Do not index locale and tags if this is a sub-resource
         */
        if (!$subResource) {
            $assoc['node_type_s'] = $nodeSource->getNodeTypeName();
            $assoc['node_name_s'] = $node->getNodeName();
            $assoc['slug_s'] = $node->getNodeName();
            $assoc['node_status_i'] = $node->getStatus()->value;
            $assoc['node_visible_b'] = $node->isVisible();
            $assoc['node_reachable_b'] = $nodeSource->isReachable();
            $assoc['created_at_dt'] = null !== $node->getCreatedAt() ? $this->formatDateTimeToUTC($node->getCreatedAt()) : null;
            $assoc['updated_at_dt'] = null !== $node->getUpdatedAt() ? $this->formatDateTimeToUTC($node->getUpdatedAt()) : null;

            if (null !== $nodeSource->getPublishedAt()) {
                $assoc['published_at_dt'] = $this->formatDateTimeToUTC($nodeSource->getPublishedAt());
            }

            if (null !== $nodeSource->getUnpublishedAt()) {
                $assoc['unpublished_at_dt'] = $this->formatDateTimeToUTC($nodeSource->getUnpublishedAt());
            }

            /*
             * Index parent node ID and name to filter on it
             */
            $parent = $node->getParent();
            if ($parent instanceof Node) {
                $assoc['node_parent_i'] = $parent->getId();
                $assoc['node_parent_s'] = $parent->getNodeName();
            }

            /*
             * `tags_txt` Must store only public, visible and user-searchable content.
             */
            $visibleSlugOut = [];
            $out = [];
            foreach ($nodeSource->getNode()->getTags()->filter(fn (Tag $tag) => $tag->isVisible())->toArray() as $tag) {
                $translatedTag = $tag->getTranslatedTagsByTranslation($nodeSource->getTranslation())->first();
                $tagName = $translatedTag ?
                    $translatedTag->getName() :
                    $tag->getTagName();
                $out[] = $event->getSolariumDocument()->cleanTextContent($tagName, false);
                $visibleSlugOut[] = $event->getSolariumDocument()->cleanTextContent($tag->getTagName(), false);
            }

            $out = array_values(array_filter(array_unique($out)));
            $visibleSlugOut = array_values(array_filter(array_unique($visibleSlugOut)));

            // Use tags_txt to be compatible with other data types
            $assoc['tags_txt'] = $out;
            // Compile all tags names into a single localized text field.
            $assoc['tags_txt_'.$lang] = implode(' ', $out);

            /*
             * `all_tags_slugs_ss` can store all tags, even technical one, this fields should not user searchable.
             */
            $allOut = array_map(
                fn (Tag $tag) => $tag->getTagName(),
                $nodeSource->getNode()->getTags()->toArray()
            );
            $allOut = array_values(array_filter(array_unique($allOut)));
            // Use all_tags_slugs_ss to be compatible with other data types
            $assoc['all_tags_slugs_ss'] = $allOut;

            // Facets compatible fields
            $assoc['facet_tags_slugs_ss'] = $visibleSlugOut;
            $assoc['facet_tags_ss'] = $out;

            $booleanFields = $fields->filter(fn (NodeTypeField $field) => $field->isBoolean());
            $this->indexSuffixedFields($booleanFields, '_b', $nodeSource, $assoc);

            $numberFields = $fields->filter(fn (NodeTypeField $field) => $field->isInteger());
            $this->indexSuffixedFields($numberFields, '_i', $nodeSource, $assoc);

            $decimalFields = $fields->filter(fn (NodeTypeField $field) => $field->isDecimal());
            $this->indexSuffixedFields($decimalFields, '_f', $nodeSource, $assoc);

            $stringFields = $fields->filter(fn (NodeTypeField $field) => $field->isEnum() || $field->isCountry() || $field->isColor() || $field->isEmail());
            $this->indexSuffixedFields($stringFields, '_s', $nodeSource, $assoc);

            $dateTimeFields = $fields->filter(fn (NodeTypeField $field) => $field->isDate() || $field->isDateTime());
            $this->indexSuffixedFields($dateTimeFields, '_dt', $nodeSource, $assoc);

            /*
             * Make sure your Solr managed-schema has a field named `*_p` with type `location` singleValued
             * <dynamicField name="*_p" type="location" indexed="true" stored="true" multiValued="false"/>
             */
            $pointFields = $fields->filter(fn (NodeTypeField $field) => $field->isGeoTag());
            foreach ($pointFields as $field) {
                $name = $field->getName();
                $name .= '_p';
                $getter = $field->getGetterName();
                $value = $nodeSource->$getter();
                $assoc[$name] = $this->formatGeoJsonFeature($value);
            }

            /*
             * Make sure your Solr managed-schema has a field named `*_ps` with type `location` multiValued
             * <dynamicField name="*_ps" type="location" indexed="true" stored="true" multiValued="true"/>
             */
            $multiPointFields = $fields->filter(fn (NodeTypeField $field) => $field->isMultiGeoTag());
            foreach ($multiPointFields as $field) {
                $name = $field->getName();
                $name .= '_ps';
                $getter = $field->getGetterName();
                $value = $nodeSource->$getter();
                $assoc[$name] = $this->formatGeoJsonFeatureCollection($value);
            }
        }

        $searchableFields = $nodeType->getSearchableFields();
        /** @var NodeTypeField $field */
        foreach ($searchableFields as $field) {
            if ($this->reservedFieldResolver->isReserved($field)) {
                continue;
            }
            $name = $field->getName();
            $getter = $field->getGetterName();
            $content = $nodeSource->$getter();
            /*
             * Strip markdown syntax
             */
            $content = $event->getSolariumDocument()->cleanTextContent($content);
            /*
             * Use locale to create field name
             * with right language
             */
            if (in_array($lang, SolariumNodeSource::$availableLocalizedTextFields)) {
                $name .= '_txt_'.$lang;
            } else {
                $name .= '_t';
            }

            $assoc[$name] = $content;
            $collection[] = $content;
        }
        /*
         * Collect data in a single field
         * for global search
         */
        $assoc['collection_txt'] = $collection;
        // Compile all text content into a single localized text field.
        $assoc['collection_txt_'.$lang] = $this->flattenTextCollection($collection);
        $event->setAssociations($assoc);
    }

    /**
     * @param iterable<NodeTypeField> $fields
     */
    protected function indexSuffixedFields(iterable $fields, string $suffix, NodesSources $nodeSource, array &$assoc): void
    {
        foreach ($fields as $field) {
            $name = $field->getName();
            $name .= $suffix;
            $getter = $field->getGetterName();
            $value = $nodeSource->$getter();
            if ($value instanceof \DateTimeInterface) {
                $assoc[$name] = $this->formatDateTimeToUTC($value);
            } elseif (null !== $value) {
                $assoc[$name] = $value;
            }
        }
    }

    protected function canIndexTitleInCollection(NodesSources $source): bool
    {
        if (method_exists($source, 'getHideTitle')) {
            return !((bool) $source->getHideTitle());
        }
        if (method_exists($source, 'getShowTitle')) {
            return (bool) $source->getShowTitle();
        }

        return $this->nodeTypesBag->get($source->getNode()->getNodeTypeName())?->isSearchable() ?? false;
    }
}
