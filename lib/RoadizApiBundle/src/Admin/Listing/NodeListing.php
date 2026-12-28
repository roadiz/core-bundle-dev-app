<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\NodePublication;
use RZ\Roadiz\ApiBundle\Admin\Report\MissingSeoMetadataReport;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\PageBlockResolver;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Nodes inside the actor's chroot (chroot included, as NodeVoter::READ), all statuses but
 * deleted by default, filtered in the query so that totals only count readable nodes. A `parent`
 * or `under` (the subtree of a node, itself included) outside the chroot is a 404. Served by `GET /api/admin/nodes`.
 *
 * `fields.{field}[operator]` filters on the value of a node-type field stored in a column of the
 * single `nodeType` given, operators depending on the field type (FIELD_OPERATORS). A node matches
 * when one of its node-sources (in `locale` when given) meets every field condition. Unknown fields, fields without a
 * column (relations, JSON, long texts) and fields the actor may not view
 * (NodeTypeFieldVoter::VIEW) are the same 400.
 *
 * `publication` (published, scheduled, unpublished) and `website` (whether a visitor finds the page) are computed for a
 * node-source by NodePublication: a node matches when one of its node-sources (in `locale` when given) has the value,
 * and meets the publication date and field conditions too.
 *
 * `translationState[de]=missing,partial` filters on the state of the nodes in a language (PageBlockResolver), whatever
 * `locale`; `exists[metaDescription]` on the effective meta-description, as the `missing_seo_metadata` report.
 *
 * Facets: `status`, `visible`, `nodeType`, `tags` (those the actor may read or attach), `translationState[{locale}]`,
 * `locale` (language of the node-sources), `publication`, `website` and `fields.{field}`, a boolean or single-choice field of the single
 * `nodeType` (same rules and 400 as field filters), counted on the filtered query. For the last four, a node counts
 * once per distinct value of its node-sources meeting the filters (in `locale` when given).
 *
 * `locale` is the language of `exists[source]`, node-source filters and facets, every language
 * without it; it filters nothing alone. `missingLocale` keeps the nodes without node-source in another language.
 * `order[title]` and `order[publishedAt]` sort on the node-source in `locale`, else in the default language. An unknown
 * locale is a 400.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class NodeListing extends AbstractQueryBuilderListing implements AdminFacetedListingInterface
{
    /** Maximum number of values of an `in` field filter. */
    public const int MAX_FIELD_VALUES = 100;

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NotPublishedNodesSourcesRepository $nodesSourcesRepository,
        private AdminNodeNormalizer $normalizer,
        private DecoratedNodeTypes $nodeTypes,
        private NodeTypeClassLocator $classLocator,
        private NodeUsageScope $usageScope,
        private SharedBlockResolver $sharedBlockResolver,
        private PageBlockResolver $pageBlockResolver,
        private AdminTagRepository $tagRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Nodes the user may read, all statuses but deleted by default, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Titles and node names.'),
            new AdminListingFilter('nodeType', 'strings', 'Node-type names.'),
            new AdminListingFilter('status', 'enums', 'Statuses (all but deleted by default).', values: array_keys(NodeStatus::allLabelsAndValues())),
            new AdminListingFilter('parent', 'id', 'Parent node id (404 when not readable).'),
            new AdminListingFilter('under', 'id', 'Node id: the node and its descendants at any level (404 when not readable).'),
            new AdminListingFilter('tags', 'ids', 'Tag ids (any of them).'),
            new AdminListingFilter('locale', 'locale', 'Language of `exists[source]`, `publication`, `website`, `publishedAt`, `unpublishedAt`, `exists[metaDescription]`, `fields.{field}` filters and facets (every language by default), see /api/admin/translations.'),
            new AdminListingFilter('exists', 'map', '`exists[source]`: nodes with a node-source (in `locale` when given) or without; `exists[tags]`: tagged nodes or untagged ones; `exists[metaDescription]`: reachable nodes with a node-source (in `locale` when given) having an effective meta-description, or open to search engines and without, as the `missing_seo_metadata` report.', values: ['source', 'tags', 'metaDescription']),
            new AdminListingFilter('missingLocale', 'locale', 'Nodes without a node-source in this language, whatever `locale`: `locale=fr&website=yes&missingLocale=de`.'),
            new AdminListingFilter('translationState', 'map', 'State in a language, whatever `locale`: `translationState[de]=missing,partial`, the key being a locale, the value one or more of `complete`, `partial` (a block shown in the default language is not translated) and `missing` (no node-source).'),
            new AdminListingFilter('nodeName', 'string', 'Exact node name.'),
            new AdminListingFilter('path', 'string', 'Path as in public URLs (`/en/about`, `/` for the home), drafts included.'),
            new AdminListingFilter('visible', 'boolean', 'Visible nodes.'),
            new AdminListingFilter('locked', 'boolean', 'Locked nodes.'),
            new AdminListingFilter('shadow', 'boolean', 'Shadow nodes.'),
            new AdminListingFilter('container', 'boolean', 'Container nodes (children hidden from the tree, listed by `parent`).'),
            new AdminListingFilter('sharedBlock', 'boolean', 'Shared blocks: nodes placed by a readable node of a node-type declaring `sharedBlock`, or held by a readable container of shared blocks.'),
            new AdminListingFilter('createdAt', 'dateRange', 'Creation date.'),
            new AdminListingFilter('updatedAt', 'dateRange', 'Last update date.'),
            new AdminListingFilter('publishedAt', 'dateRange', 'Publication date of a node-source (in `locale` when given), whatever the node status.'),
            new AdminListingFilter('unpublishedAt', 'dateRange', 'Unpublication date of a node-source (in `locale` when given), whatever the node status.'),
            new AdminListingFilter('publication', 'enums', 'Nodes with a node-source (in `locale` when given) shown now (`published`), later (`scheduled`: published node, publication date ahead) or not (`unpublished`).', values: NodePublication::PUBLICATIONS),
            new AdminListingFilter('website', 'enums', 'Whether a visitor finds the page at its address (in `locale` when given): `yes`, `scheduled`, `no`, or `none` without an address of its own (node-type not reachable, shadow node). An unavailable translation is `no`.', values: NodePublication::WEBSITE),
            new AdminListingFilter('fields.{field}', 'map', 'Value of a node-type field of the single `nodeType`, by operator: `eq`, `in` and `contains` for texts, `eq`, `lt`, `gt` and `between` (`from..to`, inclusive) for numbers and dates, `eq` for booleans, `eq` and `in` for single choices. Relations, JSON and long texts cannot be filtered.', values: ['eq', 'in', 'lt', 'gt', 'between', 'contains']),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id). `title` and `publishedAt` are those of the node-source in `locale`, else in the default language; nodes without it are first in `asc`, last in `desc`.', values: AdminNodeRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function getFacets(): array
    {
        return ['status', 'visible', 'nodeType', 'tags', 'locale', 'translationState[{locale}]', 'publication', 'website', 'fields.{field}'];
    }

    #[\Override]
    public function facets(Actor $actor, array $filters, array $names): array
    {
        // Every name is checked before the first query.
        $facets = [];
        $states = [];
        foreach (array_unique($names) as $name) {
            if (\in_array($name, ['status', 'visible', 'nodeType', 'tags', AdminNodeRepository::LOCALE_FACET, ...AdminNodeRepository::SOURCE_STATES], true)) {
                $facets[$name] = ['nodeType' === $name ? 'nodeTypeName' : $name, null, null];
                continue;
            }
            if (1 === preg_match('/^translationState\[([^\[\]]+)\]$/', $name, $matches)) {
                $states[$name] = (int) $this->translation($matches[1])->getId();
                $facets[$name] = ['translationState', null, null];
                continue;
            }
            if (!str_starts_with($name, 'fields.')) {
                throw new BadRequestHttpException(\sprintf('Unknown facet "%s", see /api/admin/listings.', $name));
            }
            [$nodeType, $field] = $this->viewableField($actor, AdminQueryFilters::strings($filters, 'nodeType'), substr($name, \strlen('fields.')), [FieldType::BOOLEAN_T, FieldType::ENUM_T], 'facet');
            /** @var class-string<NodesSources> $class */
            $class = $this->classLocator->getSourceEntityFullQualifiedClassName($nodeType);
            $facets[$name] = [$field->getVarName(), $class, $field->getType()];
        }

        [$scope, $listFilters] = $this->listFilters($actor, $filters, isset($facets['website']), array_values($states));
        $qb = null !== $listFilters ? $this->nodeRepository->createAdminListQueryBuilder($scope, false, $listFilters) : null;
        $result = [];
        foreach ($facets as $name => [$property, $class, $type]) {
            $rows = match (true) {
                null === $qb => [],
                'tags' === $name => $this->readableTags($actor, $this->nodeRepository->countTags($qb)),
                isset($states[$name]) => $this->nodeRepository->countTranslationStates($qb, $states[$name], $listFilters['translationStates'][$states[$name]]['partial']),
                default => $this->nodeRepository->countFacetValues($qb, $property, $class, self::MAX_FACET_VALUES + 1, $listFilters),
            };
            $result[$name] = [
                'values' => array_map(fn (array $row) => [
                    'value' => self::facetValue($property, $type, $row['value']),
                    'count' => $row['count'],
                ], \array_slice($rows, 0, self::MAX_FACET_VALUES)),
                'capped' => \count($rows) > self::MAX_FACET_VALUES,
            ];
        }

        return $result;
    }

    /**
     * The first tags the actor may read or attach (AdminTagReferences), one more than a facet holds.
     *
     * @param list<array{value: mixed, count: int}> $rows
     *
     * @return list<array{value: mixed, count: int}>
     */
    private function readableTags(Actor $actor, array $rows): array
    {
        $readable = [];
        foreach (array_chunk($rows, self::MAX_FACET_VALUES + 1) as $chunk) {
            $tags = [];
            foreach ($this->tagRepository->findByIds(array_map(fn (array $row) => (int) $row['value'], $chunk)) as $tag) {
                $tags[(int) $tag->getId()] = $this->authorizationChecker->isGranted($actor, TagVoter::READ, $tag) || $this->authorizationChecker->isGranted($actor, TagVoter::ATTACH, $tag);
            }
            array_push($readable, ...array_filter($chunk, fn (array $row) => $tags[(int) $row['value']] ?? false));
            if (\count($readable) > self::MAX_FACET_VALUES) {
                break;
            }
        }

        return $readable;
    }

    /**
     * Facet value as a filter accepts it: status label, boolean, id, single-choice value.
     */
    private static function facetValue(string $property, ?FieldType $type, mixed $value): string|int|bool|null
    {
        return match (true) {
            null === $value => null,
            null === $type && 'tags' === $property => (int) $value,
            null === $type && 'status' === $property => ($value instanceof NodeStatus ? $value : NodeStatus::from((int) $value))->getLabel(),
            FieldType::BOOLEAN_T === $type || 'visible' === $property && null === $type => (bool) $value,
            default => (string) $value,
        };
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, NodeVoter::SEARCH);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Node);

        return ['id' => (int) $item->getId(), 'label' => $this->normalizer->nodeLabel($item), 'labelLocale' => $this->normalizer->nodeLabelLocale($item)];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return QueryBuilder|null null when no node can match (unknown path)
     */
    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): ?QueryBuilder
    {
        [$scope, $filters] = $this->listFilters($actor, $query);
        $order = AdminQueryFilters::order($query, AdminNodeRepository::ORDER_FIELDS, 'Nodes');

        return null !== $filters ? $this->nodeRepository->createAdminListQueryBuilder($scope, false, $filters, $order) : null;
    }

    /**
     * Scope and filters of AdminNodeRepository::createAdminListQueryBuilder(), null filters when no node can match.
     *
     * @param array<string, mixed> $query
     * @param list<int>            $stateTranslations ids of the translations whose state is counted
     *
     * @return array{array<int>|null, array<string, mixed>|null}
     */
    private function listFilters(Actor $actor, array $query, bool $withWebsite = false, array $stateTranslations = []): array
    {
        $chroot = $this->chrootResolver->getChroot($actor->token?->getUser());
        $scope = null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null;

        $filters = [];
        foreach (['search', 'nodeName'] as $name) {
            if (null !== $value = AdminQueryFilters::string($query, $name)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $nodeTypes = AdminQueryFilters::strings($query, 'nodeType')) {
            $filters['nodeTypes'] = $nodeTypes;
        }
        if (null !== $fields = $this->fieldFilters($actor, $query, $nodeTypes)) {
            $filters['fields'] = $fields;
        }
        if (null !== $statuses = AdminQueryFilters::nodeStatuses($query)) {
            $filters['statuses'] = $statuses;
        }
        if (null !== $tags = AdminQueryFilters::strings($query, 'tags')) {
            $filters['tags'] = array_map(AdminQueryFilters::id(...), $tags);
        }
        if (null !== $translationId = $this->translationId($query)) {
            $filters['translation'] = $translationId;
        }
        if (null !== $missingId = $this->translationId($query, 'missingLocale')) {
            $filters['missingTranslation'] = $missingId;
        }
        $exists = AdminQueryFilters::map($query, 'exists');
        foreach (['source' => 'hasSource', 'tags' => 'hasTags', 'metaDescription' => 'hasMetaDescription'] as $key => $name) {
            if (null !== $value = AdminQueryFilters::boolean($exists, $key)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $parent = $this->readableNode($actor, $query, 'parent', 'Parent node not found.')) {
            $filters['parent'] = (int) $parent->getId();
        }
        if (null !== $under = $this->readableNode($actor, $query, 'under', 'Node not found.')) {
            $filters['under'] = $this->offspringResolver->getAllOffspringIds($under);
        }
        foreach (['visible', 'locked', 'shadow', 'container'] as $name) {
            if (null !== $value = AdminQueryFilters::boolean($query, $name)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $shared = AdminQueryFilters::boolean($query, 'sharedBlock')) {
            $filters['sharedBlock'] = [
                'shared' => $shared,
                'fields' => $this->usageScope->sharedBlockFieldNames($actor),
                'containers' => $this->sharedBlockResolver->getContainerTypes(),
                'placements' => array_keys($this->sharedBlockResolver->getPlacementFields()),
            ];
        }
        foreach (['createdAt' => 'created', 'updatedAt' => 'updated', 'publishedAt' => 'published', 'unpublishedAt' => 'unpublished'] as $name => $prefix) {
            foreach (AdminQueryFilters::dateRange($query, $name) as $bound => $date) {
                $filters[$prefix.ucfirst($bound)] = $date;
            }
        }
        foreach (['publication' => NodePublication::PUBLICATIONS, 'website' => NodePublication::WEBSITE] as $name => $accepted) {
            if (null === $values = AdminQueryFilters::strings($query, $name)) {
                continue;
            }
            if ([] !== $unknown = array_diff($values, $accepted)) {
                throw new BadRequestHttpException(\sprintf('Unknown %s "%s", expected %s.', $name, implode('", "', $unknown), implode(', ', $accepted)));
            }
            $filters[$name] = array_values(array_unique($values));
        }
        if ($withWebsite || isset($filters['website']) || isset($filters['hasMetaDescription'])) {
            $filters['reachableNodeTypes'] = array_map(fn (NodeType $nodeType) => $nodeType->getName(), $this->nodeTypes->allReachable());
        }
        if (isset($filters['hasMetaDescription'])) {
            $filters['metaDescriptionFallbacks'] = MissingSeoMetadataReport::descriptionFallbacks($this->nodeTypes, $this->classLocator);
        }
        if ($withWebsite || isset($filters['website'])) {
            // Not findAllAvailable(), cached half an hour: a scheduled count must follow the setting.
            $filters['availableTranslations'] = array_map(fn (Translation $translation) => (int) $translation->getId(), $this->translationRepository->findBy(['available' => true]));
        }
        $filters['translationStates'] = $this->translationStates($query, $stateTranslations);
        if (null !== $path = AdminQueryFilters::string($query, 'path')) {
            $nodeId = $this->resolvePath($path);
            if (null === $nodeId) {
                return [$scope, null];
            }
            $filters['id'] = $nodeId;
        }

        return [$scope, $filters];
    }

    /**
     * States accepted by translation id (none: any), with the nodes partially translated: one query by translation.
     *
     * @param array<string, mixed> $query
     * @param list<int>            $counted ids of the translations whose state is counted, filtered or not
     *
     * @return array<int, array{states: list<string>, partial: list<int>}>
     */
    private function translationStates(array $query, array $counted): array
    {
        $accepted = array_column(NodeTranslationState::cases(), 'value');
        $translations = array_fill_keys($counted, []);
        $filtered = AdminQueryFilters::map($query, 'translationState');
        foreach ($filtered as $locale => $value) {
            if (null === $value = AdminQueryFilters::string(['translationState' => $value], 'translationState')) {
                continue;
            }
            $id = (int) $this->translation((string) $locale)->getId();
            $states = array_values(array_unique(array_map(trim(...), explode(',', $value))));
            if ([] !== $unknown = array_diff($states, $accepted)) {
                throw new BadRequestHttpException(\sprintf('Unknown translation state "%s", expected %s, separated by commas.', implode('", "', $unknown), implode(', ', $accepted)));
            }
            $translations[$id] = $states;
        }
        $result = [];
        foreach ($translations as $id => $states) {
            // `missing` alone does not need them.
            $needsPartial = [NodeTranslationState::MISSING->value] !== $states || \in_array($id, $counted, true);
            $result[$id] = ['states' => $states, 'partial' => $needsPartial ? $this->pageBlockResolver->findPartiallyTranslatedIds($id) : []];
        }

        return $result;
    }

    /**
     * Node of an id parameter, null without it (404 when missing or not readable).
     *
     * @param array<string, mixed> $query
     */
    private function readableNode(Actor $actor, array $query, string $name, string $message): ?Node
    {
        if (null === $id = AdminQueryFilters::string($query, $name)) {
            return null;
        }
        $node = $this->nodeRepository->find(AdminQueryFilters::id($id));
        if (null === $node || !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node)) {
            throw new NotFoundHttpException($message);
        }

        return $node;
    }

    /**
     * Translation id of a locale parameter, null without it (400 when unknown).
     *
     * @param array<string, mixed> $query
     */
    private function translationId(array $query, string $name = 'locale'): ?int
    {
        if (null === $locale = AdminQueryFilters::string($query, $name)) {
            return null;
        }

        return (int) $this->translation($locale)->getId();
    }

    private function translation(string $locale): Translation
    {
        return $this->translationRepository->findOneBy(['locale' => $locale])
            ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
    }

    /**
     * Field conditions of the `fields.{field}[operator]` parameters, null without any.
     *
     * @param array<string, mixed>        $query
     * @param non-empty-list<string>|null $nodeTypes
     *
     * @return array{class: class-string<NodesSources>, conditions: non-empty-list<array{property: string, operator: 'eq'|'in'|'lt'|'gt'|'between'|'contains', value: mixed}>}|null
     */
    private function fieldFilters(Actor $actor, array $query, ?array $nodeTypes): ?array
    {
        $nodeType = null;
        $conditions = [];
        foreach ($query as $key => $operations) {
            if (!\is_string($key) || !str_starts_with($key, 'fields.')) {
                continue;
            }
            $filterable = array_values(array_filter(FieldType::cases(), fn (FieldType $type) => [] !== self::fieldOperators($type)));
            [$nodeType, $field] = $this->viewableField($actor, $nodeTypes, substr($key, \strlen('fields.')), $filterable, 'filter');
            $operators = self::fieldOperators($field->getType());
            if (!\is_array($operations) || [] === $operations) {
                throw new BadRequestHttpException(\sprintf('"%1$s" must be a map of operators, e.g. %1$s[eq]=value.', $key));
            }
            foreach ($operations as $operator => $value) {
                if (!\in_array($operator, $operators, true)) {
                    throw new BadRequestHttpException(\sprintf('"%s" accepts %s.', $key, implode(', ', $operators)));
                }
                $conditions[] = [
                    'property' => $field->getVarName(),
                    'operator' => $operator,
                    'value' => self::fieldValue($field->getType(), $operator, $value, \sprintf('%s[%s]', $key, $operator)),
                ];
            }
        }
        if (!$nodeType instanceof NodeType || [] === $conditions) {
            return null;
        }

        /** @var class-string<NodesSources> $class */
        $class = $this->classLocator->getSourceEntityFullQualifiedClassName($nodeType);

        return ['class' => $class, 'conditions' => $conditions];
    }

    /**
     * Field of the single `nodeType` the actor may view (NodeTypeFieldVoter::VIEW), of one of the
     * given types. Unknown, hidden and other fields are the same 400: the error reveals nothing.
     *
     * @param non-empty-list<string>|null $nodeTypes
     * @param list<FieldType>             $types
     * @param 'filter'|'facet'            $usage
     *
     * @return array{NodeType, NodeTypeField}
     */
    private function viewableField(Actor $actor, ?array $nodeTypes, string $name, array $types, string $usage): array
    {
        if (null === $nodeTypes || 1 !== \count($nodeTypes)) {
            throw new BadRequestHttpException(\sprintf('Field %ss need exactly one "nodeType".', $usage));
        }
        $nodeType = $this->nodeTypes->get($nodeTypes[0]);
        // The bag is also keyed by node-source class names.
        $field = $nodeType instanceof NodeType && $nodeType->getName() === $nodeTypes[0] ? $nodeType->getFieldByName($name) : null;
        if (
            !$nodeType instanceof NodeType
            || null === $field
            || !\in_array($field->getType(), $types, true)
            || !$this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)
        ) {
            throw new BadRequestHttpException(\sprintf('"%s" is not a %sable field of node-type "%s".', $name, $usage, $nodeTypes[0]));
        }

        return [$nodeType, $field];
    }

    /**
     * Operators of the field types stored in a column, none for the others.
     *
     * @return list<'eq'|'in'|'lt'|'gt'|'between'|'contains'>
     */
    private static function fieldOperators(FieldType $type): array
    {
        return match ($type) {
            FieldType::STRING_T, FieldType::EMAIL_T, FieldType::COLOUR_T, FieldType::COUNTRY_T => ['eq', 'in', 'contains'],
            FieldType::INTEGER_T, FieldType::DECIMAL_T, FieldType::DATE_T, FieldType::DATETIME_T => ['eq', 'lt', 'gt', 'between'],
            FieldType::BOOLEAN_T => ['eq'],
            FieldType::ENUM_T => ['eq', 'in'],
            default => [],
        };
    }

    /**
     * Typed value of a field condition: a list for `in`, two bounds for `between`.
     */
    private static function fieldValue(FieldType $type, string $operator, mixed $value, string $parameter): mixed
    {
        if ('in' === $operator) {
            $values = AdminQueryFilters::strings([$parameter => $value], $parameter)
                ?? throw new BadRequestHttpException(\sprintf('"%s" must be a list of values.', $parameter));
            if (\count($values) > self::MAX_FIELD_VALUES) {
                throw new BadRequestHttpException(\sprintf('"%s" accepts at most %d values.', $parameter, self::MAX_FIELD_VALUES));
            }

            return $values;
        }
        if (!\is_string($value)) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a string.', $parameter));
        }
        if ('between' === $operator) {
            $bounds = explode('..', $value);
            if (2 !== \count($bounds)) {
                throw new BadRequestHttpException(\sprintf('"%s" must be two values separated by "..", e.g. 1..10.', $parameter));
            }

            return array_map(fn (string $bound) => self::scalarFieldValue($type, $bound, $parameter), $bounds);
        }

        return self::scalarFieldValue($type, $value, $parameter);
    }

    private static function scalarFieldValue(FieldType $type, string $value, string $parameter): bool|int|string|\DateTimeImmutable
    {
        $value = trim($value);
        if ('' === $value) {
            throw new BadRequestHttpException(\sprintf('"%s" must not be empty.', $parameter));
        }

        return match ($type) {
            FieldType::BOOLEAN_T => match ($value) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw new BadRequestHttpException(\sprintf('"%s" must be a boolean.', $parameter)),
            },
            FieldType::INTEGER_T => 1 === preg_match('/^-?\d{1,18}$/', $value)
                ? (int) $value
                : throw new BadRequestHttpException(\sprintf('"%s" must be an integer.', $parameter)),
            FieldType::DECIMAL_T => 1 === preg_match('/^-?\d{1,18}(\.\d{1,18})?$/', $value)
                ? $value
                : throw new BadRequestHttpException(\sprintf('"%s" must be a number.', $parameter)),
            FieldType::DATE_T, FieldType::DATETIME_T => self::dateFieldValue($value, $parameter),
            default => $value,
        };
    }

    private static function dateFieldValue(string $value, string $parameter): \DateTimeImmutable
    {
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a date.', $parameter));
        }
    }

    /**
     * Node of a path as in public URLs (`/{locale}/{nodeName or URL alias}`, `/` for the home),
     * whatever its publication status (archived and deleted nodes excepted).
     */
    private function resolvePath(string $path): ?int
    {
        $tokens = array_values(array_filter(explode('/', $path), fn (string $token) => '' !== $token));
        $translation = isset($tokens[0]) ? $this->translationRepository->findOneByLocaleOrOverrideLocale(mb_strtolower($tokens[0])) : null;
        if (null !== $translation) {
            array_shift($tokens);
        }
        $translation ??= $this->translationRepository->findDefault();
        if (null === $translation) {
            return null;
        }

        $source = [] === $tokens
            ? $this->nodesSourcesRepository->findOneHomeByTranslation($translation)
            : $this->nodesSourcesRepository->findOneByIdentifierAndTranslation(mb_strtolower($tokens[\count($tokens) - 1]), $translation);

        return $source?->getNode()->getId();
    }
}
