<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Nodes inside the actor's chroot (chroot included, as NodeVoter::READ), all statuses but
 * deleted by default, filtered in the query so that totals only count readable nodes. A `parent`
 * outside the chroot is a 404. Served by `GET /api/admin/nodes`.
 *
 * `fields.{field}[operator]` filters on the value of a node-type field stored in a column of the
 * single `nodeType` given, operators depending on the field type (FIELD_OPERATORS). A node matches
 * when one of its node-sources (in `locale` when given) meets every field condition. Unknown fields, fields without a
 * column (relations, JSON, long texts) and fields the actor may not view
 * (NodeTypeFieldVoter::VIEW) are the same 400.
 *
 * Facets: `status`, `visible` and `fields.{field}`, a boolean or single-choice field of the single
 * `nodeType` (same rules and 400 as field filters), counted on the filtered query: a node counts
 * once per distinct value of its node-sources (in `locale` when given).
 *
 * `locale` is the language of `exists[source]`, field filters and field facets, every language
 * without it; it filters nothing alone. An unknown locale is a 400.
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
            new AdminListingFilter('tags', 'ids', 'Tag ids (any of them).'),
            new AdminListingFilter('locale', 'locale', 'Language of `exists[source]`, `fields.{field}` filters and facets (every language by default), see /api/admin/translations.'),
            new AdminListingFilter('exists', 'map', '`exists[source]`: nodes with a node-source (in `locale` when given) or without; `exists[tags]`: tagged nodes or untagged ones.', values: ['source', 'tags']),
            new AdminListingFilter('nodeName', 'string', 'Exact node name.'),
            new AdminListingFilter('path', 'string', 'Path as in public URLs (`/en/about`, `/` for the home), drafts included.'),
            new AdminListingFilter('visible', 'boolean', 'Visible nodes.'),
            new AdminListingFilter('locked', 'boolean', 'Locked nodes.'),
            new AdminListingFilter('shadow', 'boolean', 'Shadow nodes.'),
            new AdminListingFilter('container', 'boolean', 'Container nodes (children hidden from the tree, listed by `parent`).'),
            new AdminListingFilter('sharedBlock', 'boolean', 'Shared blocks: nodes placed by a readable node of a node-type declaring `sharedBlock`, or held by a readable container of shared blocks.'),
            new AdminListingFilter('createdAt', 'dateRange', 'Creation date.'),
            new AdminListingFilter('updatedAt', 'dateRange', 'Last update date.'),
            new AdminListingFilter('fields.{field}', 'map', 'Value of a node-type field of the single `nodeType`, by operator: `eq`, `in` and `contains` for texts, `eq`, `lt`, `gt` and `between` (`from..to`, inclusive) for numbers and dates, `eq` for booleans, `eq` and `in` for single choices. Relations, JSON and long texts cannot be filtered.', values: ['eq', 'in', 'lt', 'gt', 'between', 'contains']),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminNodeRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function getFacets(): array
    {
        return ['status', 'visible', 'fields.{field}'];
    }

    #[\Override]
    public function facets(Actor $actor, array $filters, array $names): array
    {
        // Every name is checked before the first query.
        $facets = [];
        foreach (array_unique($names) as $name) {
            if (\in_array($name, AdminNodeRepository::FACET_FIELDS, true)) {
                $facets[$name] = [$name, null, null];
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

        $qb = $this->createQueryBuilder($actor, $filters);
        $translationId = $this->translationId($filters);
        $result = [];
        foreach ($facets as $name => [$property, $class, $type]) {
            $rows = null !== $qb ? $this->nodeRepository->countFacetValues($qb, $property, $class, self::MAX_FACET_VALUES + 1, $translationId) : [];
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
     * Facet value as a filter accepts it: status label, boolean, single-choice value.
     */
    private static function facetValue(string $property, ?FieldType $type, mixed $value): string|bool|null
    {
        return match (true) {
            null === $value => null,
            null === $type && 'status' === $property => ($value instanceof NodeStatus ? $value : NodeStatus::from((int) $value))->getLabel(),
            null === $type || FieldType::BOOLEAN_T === $type => (bool) $value,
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

        return ['id' => (int) $item->getId(), 'label' => $this->normalizer->nodeLabel($item)];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return QueryBuilder|null null when no node can match (unknown path)
     */
    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): ?QueryBuilder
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
        $exists = AdminQueryFilters::map($query, 'exists');
        foreach (['source' => 'hasSource', 'tags' => 'hasTags'] as $key => $name) {
            if (null !== $value = AdminQueryFilters::boolean($exists, $key)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $parent = AdminQueryFilters::string($query, 'parent')) {
            $parentNode = $this->nodeRepository->find(AdminQueryFilters::id($parent));
            if (null === $parentNode || !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $parentNode)) {
                throw new NotFoundHttpException('Parent node not found.');
            }
            $filters['parent'] = (int) $parentNode->getId();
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
        foreach (['createdAt' => 'created', 'updatedAt' => 'updated'] as $name => $prefix) {
            foreach (AdminQueryFilters::map($query, $name) as $bound => $value) {
                if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                    throw new BadRequestHttpException(\sprintf('"%s" accepts "after" and "before" dates.', $name));
                }
                try {
                    $filters[$prefix.ucfirst($bound)] = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                } catch (\Exception) {
                    throw new BadRequestHttpException(\sprintf('"%s[%s]" must be a date.', $name, $bound));
                }
            }
        }
        $order = AdminQueryFilters::order($query, AdminNodeRepository::ORDER_FIELDS, 'Nodes');
        if (null !== $path = AdminQueryFilters::string($query, 'path')) {
            $nodeId = $this->resolvePath($path);
            if (null === $nodeId) {
                return null;
            }
            $filters['id'] = $nodeId;
        }

        return $this->nodeRepository->createAdminListQueryBuilder($scope, false, $filters, $order);
    }

    /**
     * Translation id of the `locale` parameter, null without it (400 when unknown).
     *
     * @param array<string, mixed> $query
     */
    private function translationId(array $query): ?int
    {
        if (null === $locale = AdminQueryFilters::string($query, 'locale')) {
            return null;
        }
        $translation = $this->translationRepository->findOneBy(['locale' => $locale])
            ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));

        return (int) $translation->getId();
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
