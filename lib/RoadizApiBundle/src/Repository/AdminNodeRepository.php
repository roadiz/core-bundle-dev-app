<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingQuery;
use RZ\Roadiz\ApiBundle\Admin\Node\NodePublication;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\PublicationWindow;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;

/**
 * Node queries of the administration API: every status, no realm nor publication filter (as in
 * the back-office), restricted to the actor's scope (chroot and its descendants).
 *
 * @extends ServiceEntityRepository<Node>
 *
 * @internal
 */
final class AdminNodeRepository extends ServiceEntityRepository
{
    /** LIKE patterns of a Markdown root-relative link: inline (`](/`) or reference definition (`]: /`). */
    public const array MARKDOWN_LINK_PATTERNS = ['%](/%', '%]: /%'];

    /** Sortable fields: those of the node, then those of its node-source (SOURCE_ORDER_FIELDS). */
    public const array ORDER_FIELDS = ['id', 'nodeName', 'position', 'createdAt', 'updatedAt', ...self::SOURCE_ORDER_FIELDS];

    /** Sorted on the node-source in one language, the default one without `translation` filter. */
    private const array SOURCE_ORDER_FIELDS = ['title', 'publishedAt'];

    /** Node properties counted by value (countFacetValues()). */
    public const array FACET_FIELDS = ['status', 'visible', 'nodeTypeName'];

    /** Values computed for a node-source, filtered and counted by value (sourceStateDql()). */
    public const array SOURCE_STATES = ['publication', 'website'];

    /** Facet counting the nodes by language of their node-sources. */
    public const string LOCALE_FACET = 'locale';

    /** Filters on the columns of a node-source, met together by one of them. */
    private const array SOURCE_CONDITIONS = [
        'publishedAfter' => '%s.publishedAt >= :publishedAfter',
        'publishedBefore' => '%s.publishedAt <= :publishedBefore',
        'unpublishedAfter' => '%s.unpublishedAt >= :unpublishedAfter',
        'unpublishedBefore' => '%s.unpublishedAt <= :unpublishedBefore',
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Node::class);
    }

    /**
     * Nodes with these ids, whatever their status, sorted by id.
     *
     * @param list<int|string> $ids
     *
     * @return list<Node>
     */
    public function findByIds(array $ids): array
    {
        return $this->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    /**
     * Sorted node list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array<int>|null $scope                 ids of the actor's chroot and its descendants, null without chroot
     * @param bool            $publishedOutsideScope whether published nodes outside the scope are kept
     *                                               (pickable references, as in the back-office explorer)
     * @param array{
     *     search?: string,
     *     nodeTypes?: list<string>,
     *     statuses?: list<NodeStatus>,
     *     parent?: int,
     *     under?: list<int>,
     *     root?: true,
     *     tags?: list<int>,
     *     nodeName?: string,
     *     id?: int,
     *     visible?: bool,
     *     locked?: bool,
     *     shadow?: bool,
     *     container?: bool,
     *     createdAfter?: \DateTimeImmutable,
     *     createdBefore?: \DateTimeImmutable,
     *     updatedAfter?: \DateTimeImmutable,
     *     updatedBefore?: \DateTimeImmutable,
     *     fields?: array{class: class-string<NodesSources>, conditions: non-empty-list<array{property: string, operator: 'eq'|'in'|'lt'|'gt'|'between'|'contains', value: mixed}>},
     *     publishedAfter?: \DateTimeImmutable,
     *     publishedBefore?: \DateTimeImmutable,
     *     unpublishedAfter?: \DateTimeImmutable,
     *     unpublishedBefore?: \DateTimeImmutable,
     *     publication?: non-empty-list<value-of<NodePublication::PUBLICATIONS>>,
     *     website?: non-empty-list<value-of<NodePublication::WEBSITE>>,
     *     reachableNodeTypes?: list<string>,
     *     availableTranslations?: list<int>,
     *     translation?: int,
     *     hasSource?: bool,
     *     missingTranslation?: int,
     *     hasTags?: bool,
     *     hasMetaDescription?: bool,
     *     metaDescriptionFallbacks?: array<string, array{class: class-string<NodesSources>, property: string}>,
     *     translationStates?: array<int, array{states: list<value-of<NodeTranslationState>>, partial: list<int>}>,
     *     sharedBlock?: array{shared: bool, fields: array<string, list<string>>, containers: list<string>, placements: list<string>},
     * } $filters `fields` (node-type field conditions, on the generated class of the node-type), publication dates,
     *            `publication` and `website` are met together by one node-source of the node (in `translation`
     *            when given, else any); `website` needs `reachableNodeTypes` and `availableTranslations`; `hasSource`: with a node-source (in `translation` when given) or without;
     *            `missingTranslation`: without node-source in this translation, whatever `translation`; `under`: among these node ids (a subtree, narrowing the scope without changing what is readable);
     *            `hasTags`: tagged or not; `sharedBlock`: see filterBySharedBlock();
     *            `hasMetaDescription`: with an effective meta-description or without, as findSourcesMissingSeoMetadata(), met with the other conditions
     *            on a node-source (needs `reachableNodeTypes` and `metaDescriptionFallbacks`);
     *            `translationStates`: one of the states (any when empty) in each of these translations, given the ids of the nodes partially translated
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order SOURCE_ORDER_FIELDS sort on the node-source in `translation`, else in the default
     *                                                                 translation: a node without it is kept, sorted as an empty value (first in `ASC`)
     */
    public function createAdminListQueryBuilder(?array $scope, bool $publishedOutsideScope, array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('n');

        if (null !== $scope) {
            $inScope = $qb->expr()->in('n.id', ':scope');
            $qb->andWhere($publishedOutsideScope ? $qb->expr()->orX($inScope, $qb->expr()->eq('n.status', ':published')) : $inScope)
                ->setParameter('scope', $scope);
            if ($publishedOutsideScope) {
                $qb->setParameter('published', NodeStatus::PUBLISHED);
            }
        }

        if (isset($filters['statuses'])) {
            $qb->andWhere($qb->expr()->in('n.status', ':statuses'))
                ->setParameter('statuses', array_map(fn (NodeStatus $status) => $status->value, $filters['statuses']));
        } else {
            $qb->andWhere($qb->expr()->lte('n.status', ':maxStatus'))->setParameter('maxStatus', NodeStatus::ARCHIVED);
        }

        if (isset($filters['search'])) {
            $titles = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(ns.node)')
                ->from(NodesSources::class, 'ns')
                ->andWhere('LOWER(ns.title) LIKE :search');
            $qb->andWhere($qb->expr()->orX(
                'LOWER(n.nodeName) LIKE :search',
                $qb->expr()->in('n.id', $titles->getDQL()),
            ))->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }

        if (isset($filters['tags'])) {
            $tagged = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(nt.node)')
                ->from(NodesTags::class, 'nt')
                ->andWhere('IDENTITY(nt.tag) IN (:tags)');
            $qb->andWhere($qb->expr()->in('n.id', $tagged->getDQL()))->setParameter('tags', $filters['tags']);
        }

        if (isset($filters['nodeTypes'])) {
            $qb->andWhere($qb->expr()->in('n.nodeTypeName', ':nodeTypes'))->setParameter('nodeTypes', $filters['nodeTypes']);
        }

        if (isset($filters['hasSource'])) {
            $sources = $this->getEntityManager()->createQueryBuilder()
                ->select('ens.id')
                ->from(NodesSources::class, 'ens')
                ->andWhere('ens.node = n');
            if (isset($filters['translation'])) {
                $sources->andWhere('IDENTITY(ens.translation) = :translation');
                $qb->setParameter('translation', $filters['translation']);
            }
            $qb->andWhere(($filters['hasSource'] ? '' : 'NOT ').'EXISTS ('.$sources->getDQL().')');
        }

        if (isset($filters['missingTranslation'])) {
            $qb->andWhere(\sprintf('NOT EXISTS (SELECT mts.id FROM %s mts WHERE mts.node = n AND IDENTITY(mts.translation) = :missingTranslation)', NodesSources::class))
                ->setParameter('missingTranslation', $filters['missingTranslation']);
        }

        foreach ($filters['translationStates'] ?? [] as $translationId => ['states' => $states, 'partial' => $partialIds]) {
            if ([] === $states) {
                continue;
            }
            if ([NodeTranslationState::MISSING->value] !== $states) {
                // An empty IN () would be invalid SQL: 0 is no id.
                $qb->setParameter('partialNodes'.$translationId, [0, ...$partialIds], ArrayParameterType::INTEGER);
            }
            $conditions = array_map(fn (string $state) => match (NodeTranslationState::from($state)) {
                NodeTranslationState::MISSING => 'NOT '.$this->translatedDql($qb, $translationId, 'mis'),
                NodeTranslationState::PARTIAL => \sprintf('n.id IN (:partialNodes%d)', $translationId),
                NodeTranslationState::COMPLETE => \sprintf('(%s AND n.id NOT IN (:partialNodes%d))', $this->translatedDql($qb, $translationId, 'com'), $translationId),
            }, $states);
            $qb->andWhere($qb->expr()->orX(...$conditions));
        }

        if (isset($filters['hasTags'])) {
            $tagged = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(ent.node)')
                ->from(NodesTags::class, 'ent');
            $qb->andWhere($filters['hasTags'] ? $qb->expr()->in('n.id', $tagged->getDQL()) : $qb->expr()->notIn('n.id', $tagged->getDQL()));
        }

        if (isset($filters['root'])) {
            $qb->andWhere('n.parent IS NULL');
        }

        foreach ([
            'parent' => 'IDENTITY(n.parent) = :parent',
            'under' => 'n.id IN (:under)',
            'nodeName' => 'n.nodeName = :nodeName',
            'id' => 'n.id = :id',
            'visible' => 'n.visible = :visible',
            'locked' => 'n.locked = :locked',
            'shadow' => 'n.shadow = :shadow',
            'container' => 'n.hideChildren = :container',
            'createdAfter' => 'n.createdAt >= :createdAfter',
            'createdBefore' => 'n.createdAt <= :createdBefore',
            'updatedAfter' => 'n.updatedAt >= :updatedAfter',
            'updatedBefore' => 'n.updatedAt <= :updatedBefore',
        ] as $filter => $condition) {
            if (isset($filters[$filter])) {
                $qb->andWhere($condition)->setParameter($filter, $filters[$filter]);
            }
        }

        if ([] !== array_intersect_key($filters, ['fields' => true, 'publication' => true, 'website' => true, 'hasMetaDescription' => true] + self::SOURCE_CONDITIONS)) {
            $conditions = $this->sourceConditions($qb, 'fv', $filters);
            $qb->andWhere(null !== $conditions
                ? $qb->expr()->in('n.id', \sprintf('SELECT IDENTITY(fv.node) FROM %s fv WHERE %s', $filters['fields']['class'] ?? NodesSources::class, implode(' AND ', $conditions)))
                : '1 = 0');
        }

        if (isset($filters['sharedBlock'])) {
            $this->filterBySharedBlock($qb, $scope, ...$filters['sharedBlock']);
        }

        if ([] !== array_intersect(array_keys($order), self::SOURCE_ORDER_FIELDS)) {
            // At most one node-source by node and translation (unique constraint): rows are not multiplied.
            if (isset($filters['translation'])) {
                $qb->leftJoin('n.nodeSources', 'ons', 'WITH', 'IDENTITY(ons.translation) = :translation')
                    ->setParameter('translation', $filters['translation']);
            } else {
                $this->joinDefaultSource($qb, 'n', 'ons');
            }
        }
        foreach ($order as $field => $direction) {
            $qb->addOrderBy((\in_array($field, self::SOURCE_ORDER_FIELDS, true) ? 'ons.' : 'n.').$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('n.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Keeps the shared blocks (or the other nodes): nodes placed by a node (all statuses but deleted) of the scope
     * in one of the fields, or whose parent, in the scope too, is a container; a placement is never one. What the
     * actor may not read outside the scope is not revealed.
     *
     * @param array<int>|null             $scope      ids bound as `:scope`, null for every node
     * @param array<string, list<string>> $fields     viewable shared block field names by placement node-type name
     * @param list<string>                $containers container node-type names
     * @param list<string>                $placements placement node-type names
     */
    private function filterBySharedBlock(QueryBuilder $qb, ?array $scope, bool $shared, array $fields, array $containers, array $placements): void
    {
        $conditions = [];
        if ([] !== $fields) {
            $placed = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(sbr.nodeB)')
                ->from(NodesToNodes::class, 'sbr')
                ->innerJoin('sbr.nodeA', 'sbn')
                ->andWhere('sbn.status <> :sharedBlockDeleted')
                ->setParameter('sharedBlockDeleted', NodeStatus::DELETED);
            $this->restrictToNodes($placed, 'sbn', 'sbr.fieldName', null, $fields);
            if (null !== $scope) {
                $placed->andWhere('sbn.id IN (:scope)');
            }
            foreach ($placed->getParameters() as $parameter) {
                $qb->setParameter($parameter->getName(), $parameter->getValue());
            }
            $conditions[] = \sprintf('n.id IN (%s)', $placed->getDQL());
        }
        if ([] !== $containers) {
            $held = $this->getEntityManager()->createQueryBuilder()
                ->select('sbh.id')
                ->from(Node::class, 'sbh')
                ->innerJoin('sbh.parent', 'sbp')
                ->andWhere('sbp.nodeTypeName IN (:sharedBlockContainers)');
            if (null !== $scope) {
                $held->andWhere('sbp.id IN (:scope)');
            }
            $qb->setParameter('sharedBlockContainers', $containers);
            $conditions[] = \sprintf('n.id IN (%s)', $held->getDQL());
        }
        if ([] === $conditions) {
            if ($shared) {
                $qb->andWhere('1 = 0');
            }

            return;
        }
        $condition = \sprintf('((%s) AND n.nodeTypeName NOT IN (:sharedBlockPlacements))', implode(' OR ', $conditions));
        $qb->andWhere($shared ? $condition : 'NOT '.$condition)->setParameter('sharedBlockPlacements', $placements);
    }

    /**
     * Placements of the nodes: nodes of the scope (all statuses but deleted) referencing them in one of the
     * fields, sorted by id: `{node, nodeName, nodeType, title, status, visible, locales, field}`, title of the default
     * translation.
     *
     * @param list<int>|null              $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>> $fields viewable shared block field names by placement node-type name
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findPlacements(int $nodeId, ?array $scope, array $fields, int $offset, int $limit): array
    {
        $qb = $this->createPlacementsQueryBuilder([$nodeId], $scope, $fields);
        if (null === $qb) {
            return [[], 0];
        }
        $total = $this->countPlacements([$nodeId], $scope, $fields)[$nodeId] ?? 0;
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }
        $this->joinDefaultSource($qb)
            ->select('n.id AS node', 'n.nodeName AS nodeName', 'n.nodeTypeName AS nodeType', 'dns.title AS title', 'n.status AS status', 'n.visible AS visible')
            ->distinct()
            ->orderBy('n.id');
        $rows = $this->nodeRows($qb->setFirstResult($offset)->setMaxResults($limit));
        $locales = $this->findSourceLocales(array_column($rows, 'node'));

        return [array_map(fn (array $row) => [
            ...$row,
            'status' => self::statusLabel($row['status']),
            'locales' => $locales[$row['node']] ?? [],
            'field' => $fields[$row['nodeType']][0],
        ], $rows), $total];
    }

    /**
     * Total of findPlacements() for each node, in one query.
     *
     * @param non-empty-list<int>         $nodeIds
     * @param list<int>|null              $scope
     * @param array<string, list<string>> $fields
     *
     * @return array<int, int> by node id, a node without placement missing
     */
    public function countPlacements(array $nodeIds, ?array $scope, array $fields): array
    {
        $qb = $this->createPlacementsQueryBuilder($nodeIds, $scope, $fields);

        $counts = [];
        if (null !== $qb) {
            foreach ($this->countGroupedBy($qb->innerJoin('u.nodeB', 'b'), 'b.id', 'DISTINCT n.id') as $nodeId => $count) {
                $counts[(int) $nodeId] = $count;
            }
        }

        return $counts;
    }

    /**
     * @param non-empty-list<int>         $nodeIds
     * @param list<int>|null              $scope
     * @param array<string, list<string>> $fields
     */
    private function createPlacementsQueryBuilder(array $nodeIds, ?array $scope, array $fields): ?QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->from(NodesToNodes::class, 'u')
            ->innerJoin('u.nodeA', 'n')
            ->andWhere('IDENTITY(u.nodeB) IN (:nodes)')
            ->andWhere('n.status <> :deleted')
            ->setParameter('nodes', $nodeIds)
            ->setParameter('deleted', NodeStatus::DELETED);

        return $this->restrictToNodes($qb, 'n', 'u.fieldName', $scope, $fields) ? $qb : null;
    }

    /**
     * Conditions of the filters on one node-source (`$source`, of the class of `fields` when given), its values bound
     * to the query: field values, publication dates, `publication`, `website`, `hasMetaDescription` and `translation`. Properties are checked
     * against the Doctrine mapping: null, nothing matches, when the class does not map one (node-type not regenerated yet).
     *
     * @param array{
     *     fields?: array{class: class-string<NodesSources>, conditions: non-empty-list<array{property: string, operator: 'eq'|'in'|'lt'|'gt'|'between'|'contains', value: mixed}>},
     *     publication?: list<string>,
     *     website?: list<string>,
     *     hasMetaDescription?: bool,
     *     metaDescriptionFallbacks?: array<string, array{class: class-string<NodesSources>, property: string}>,
     *     reachableNodeTypes?: list<string>,
     *     translation?: int,
     *     ...
     * } $filters see createAdminListQueryBuilder()
     *
     * @return list<string>|null
     */
    private function sourceConditions(QueryBuilder $qb, string $source, array $filters): ?array
    {
        $where = [];
        if (isset($filters['fields'])) {
            $class = $filters['fields']['class'];
            $metadata = class_exists($class) ? $this->getEntityManager()->getClassMetadata($class) : null;
            foreach ($filters['fields']['conditions'] as $index => ['property' => $property, 'operator' => $operator, 'value' => $value]) {
                if (null === $metadata || !$metadata->hasField($property)) {
                    return null;
                }
                $column = $source.'.'.$property;
                $parameter = 'fieldValue'.$index;
                $where[] = match ($operator) {
                    'eq' => $column.' = :'.$parameter,
                    'in' => $column.' IN (:'.$parameter.')',
                    'lt' => $column.' < :'.$parameter,
                    'gt' => $column.' > :'.$parameter,
                    'between' => \sprintf('%1$s BETWEEN :%2$sFrom AND :%2$sTo', $column, $parameter),
                    'contains' => \sprintf('LOWER(%s) LIKE :%s', $column, $parameter),
                };
                if ('between' === $operator && \is_array($value)) {
                    $qb->setParameter($parameter.'From', $value[0])->setParameter($parameter.'To', $value[1]);
                } elseif ('contains' === $operator && \is_string($value)) {
                    $qb->setParameter($parameter, '%'.addcslashes(mb_strtolower($value), '%_\\').'%');
                } else {
                    $qb->setParameter($parameter, $value);
                }
            }
        }
        foreach (self::SOURCE_CONDITIONS as $filter => $condition) {
            if (isset($filters[$filter])) {
                $where[] = \sprintf($condition, $source);
                $qb->setParameter($filter, $filters[$filter]);
            }
        }
        foreach (self::SOURCE_STATES as $state) {
            if (isset($filters[$state])) {
                // DQL has no `CASE … END IN (…)`.
                $dql = $this->sourceStateDql($qb, $source, $state, $filters);
                $where[] = '('.implode(' OR ', array_map(function (int $index, string $value) use ($qb, $dql, $state): string {
                    $qb->setParameter($state.$index, $value);

                    return \sprintf('%s = :%s%d', $dql, $state, $index);
                }, array_keys($filters[$state]), $filters[$state])).')';
            }
        }
        if (isset($filters['hasMetaDescription'])) {
            $missing = $this->metaDescriptionMissingDql($source, $source.'Fallback', $filters['metaDescriptionFallbacks'] ?? []);
            $where[] = 'n.nodeTypeName IN (:reachableNodeTypes)';
            $where[] = $filters['hasMetaDescription'] ? \sprintf('NOT (%s)', $missing) : \sprintf('%s.noIndex = false AND (%s)', $source, $missing);
            $qb->setParameter('reachableNodeTypes', ['', ...$filters['reachableNodeTypes'] ?? []], ArrayParameterType::STRING);
        }
        if (isset($filters['translation'])) {
            $where[] = \sprintf('IDENTITY(%s.translation) = :translation', $source);
            $qb->setParameter('translation', $filters['translation']);
        }

        return $where;
    }

    /**
     * State in a translation of the node `n` of the query (NodeTranslationState), as PageBlockResolver computes it.
     *
     * @param list<int> $partialIds nodes partially translated
     */
    private function translationStateDql(QueryBuilder $qb, int $translationId, array $partialIds): string
    {
        // An empty IN () would be invalid SQL: 0 is no id.
        $qb->setParameter('partialNodes'.$translationId, [0, ...$partialIds], ArrayParameterType::INTEGER);

        return \sprintf(
            "CASE WHEN NOT %s THEN '%s' WHEN n.id IN (:partialNodes%d) THEN '%s' ELSE '%s' END",
            $this->translatedDql($qb, $translationId, 'facet'),
            NodeTranslationState::MISSING->value,
            $translationId,
            NodeTranslationState::PARTIAL->value,
            NodeTranslationState::COMPLETE->value,
        );
    }

    /**
     * Whether the node `n` of the query has a node-source in a translation.
     *
     * @param string $prefix of the subquery alias, unique in the query
     */
    private function translatedDql(QueryBuilder $qb, int $translationId, string $prefix): string
    {
        $qb->setParameter('stateTranslation'.$translationId, $translationId);

        return \sprintf('EXISTS (SELECT %1$s.id FROM %2$s %1$s WHERE %1$s.node = n AND IDENTITY(%1$s.translation) = :stateTranslation%3$d)', $prefix.'State'.$translationId, NodesSources::class, $translationId);
    }

    /**
     * Whether a node-source has no effective meta-description, see findSourcesMissingSeoMetadata().
     *
     * @param string                                                                    $prefix    of the subquery aliases, unique in the query
     * @param array<string, array{class: class-string<NodesSources>, property: string}> $fallbacks
     */
    private function metaDescriptionMissingDql(string $source, string $prefix, array $fallbacks): string
    {
        $em = $this->getEntityManager();
        $usableFallbacks = array_values(array_filter(
            $fallbacks,
            fn (array $fallback) => class_exists($fallback['class']) && $em->getClassMetadata($fallback['class'])->hasField($fallback['property']),
        ));

        return "LENGTH($source.metaDescription) <= 20".([] !== $usableFallbacks ? " AND ($source.metaDescription <> '' OR NOT (".implode(' OR ', array_map(
            fn (int $index, array $fallback) => \sprintf('%4$s.id IN (SELECT %1$s.id FROM %2$s %1$s WHERE LENGTH(%1$s.%3$s) > 20)', $prefix.$index, $fallback['class'], $fallback['property'], $source),
            array_keys($usableFallbacks),
            $usableFallbacks,
        )).'))' : '');
    }

    /**
     * Value of a node-source as NodePublication computes it, for the node `n` of the query.
     *
     * @param value-of<self::SOURCE_STATES>                                                    $state
     * @param array{reachableNodeTypes?: list<string>, availableTranslations?: list<int>, ...} $filters
     */
    private function sourceStateDql(QueryBuilder $qb, string $source, string $state, array $filters): string
    {
        $published = (string) PublicationWindow::published($qb, 'n', $source);
        $scheduled = \sprintf(
            'n.status = :publication_window_status AND %1$s.publishedAt > :publication_window_now AND (%1$s.unpublishedAt IS NULL OR %1$s.unpublishedAt > %1$s.publishedAt)',
            $source,
        );
        if ('publication' === $state) {
            return \sprintf(
                "CASE WHEN %s THEN '%s' WHEN %s THEN '%s' ELSE '%s' END",
                $published,
                NodePublication::PUBLISHED,
                $scheduled,
                NodePublication::SCHEDULED,
                NodePublication::UNPUBLISHED,
            );
        }

        // An empty IN () would be invalid SQL: no node-type has an empty name, 0 is no id.
        $qb->setParameter('reachableNodeTypes', ['', ...$filters['reachableNodeTypes'] ?? []], ArrayParameterType::STRING)
            ->setParameter('availableTranslations', [0, ...$filters['availableTranslations'] ?? []], ArrayParameterType::INTEGER);

        return \sprintf(
            "CASE WHEN n.shadow = true OR n.nodeTypeName NOT IN (:reachableNodeTypes) THEN '%s' WHEN IDENTITY(%s.translation) NOT IN (:availableTranslations) THEN '%s' WHEN %s THEN '%s' WHEN %s THEN '%s' ELSE '%s' END",
            NodePublication::WEBSITE_NONE,
            $source,
            NodePublication::WEBSITE_NO,
            $published,
            NodePublication::WEBSITE_YES,
            $scheduled,
            NodePublication::WEBSITE_SCHEDULED,
            NodePublication::WEBSITE_NO,
        );
    }

    /**
     * Number of distinct nodes of a createAdminListQueryBuilder() query by value of a node
     * property (FACET_FIELDS), or of a node-source: its locale (LOCALE_FACET), a computed value (SOURCE_STATES) or a property of the class, a node
     * counted once per distinct value of its node-sources meeting the filters. The most frequent first, then by value.
     * A property the class does not map (node-type not regenerated yet) has no value.
     *
     * @param class-string<NodesSources>|null $sourceClass null for a node property or a computed value
     * @param array<string, mixed>            $filters     those of the query
     *
     * @return list<array{value: mixed, count: int}>
     */
    public function countFacetValues(QueryBuilder $listQueryBuilder, string $property, ?string $sourceClass, int $limit, array $filters): array
    {
        $qb = clone $listQueryBuilder;
        if (null === $sourceClass && \in_array($property, self::FACET_FIELDS, true)) {
            return AdminListingQuery::countByValue($qb, 'n.'.$property, 'n.id', $limit);
        }

        $state = null === $sourceClass;
        if ($state && self::LOCALE_FACET !== $property && !\in_array($property, self::SOURCE_STATES, true)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a node facet.', $property));
        }
        $class = $sourceClass ?? $filters['fields']['class'] ?? NodesSources::class;
        if (!class_exists($class) || (!$state && !$this->getEntityManager()->getClassMetadata($class)->hasField($property))) {
            return [];
        }
        $conditions = $this->sourceConditions($qb, 'facet', $filters);
        if (null === $conditions) {
            return [];
        }
        $qb->innerJoin($class, 'facet', 'WITH', implode(' AND ', ['facet.node = n', ...$conditions]));
        if ($state && self::LOCALE_FACET === $property) {
            $qb->innerJoin('facet.translation', 'facetTranslation');
        }
        $value = match (true) {
            !$state => 'facet.'.$property,
            \in_array($property, self::SOURCE_STATES, true) => $this->sourceStateDql($qb, 'facet', $property, $filters),
            default => 'facetTranslation.locale',
        };

        return AdminListingQuery::countByValue($qb, $value, 'n.id', $limit);
    }

    /**
     * Number of nodes of a createAdminListQueryBuilder() query by state in a translation.
     *
     * @param list<int> $partialIds see translationStateDql()
     *
     * @return list<array{value: mixed, count: int}>
     */
    public function countTranslationStates(QueryBuilder $listQueryBuilder, int $translationId, array $partialIds): array
    {
        $qb = clone $listQueryBuilder;

        return AdminListingQuery::countByValue($qb, $this->translationStateDql($qb, $translationId, $partialIds), 'n.id', \count(NodeTranslationState::cases()));
    }

    /**
     * Number of nodes of a createAdminListQueryBuilder() query by tag id, every tag, the most frequent first.
     *
     * @return list<array{value: mixed, count: int}>
     */
    public function countTags(QueryBuilder $listQueryBuilder): array
    {
        $qb = (clone $listQueryBuilder)->innerJoin(NodesTags::class, 'facetTag', 'WITH', 'facetTag.node = n');

        return AdminListingQuery::countByValue($qb, 'IDENTITY(facetTag.tag)', 'n.id');
    }

    /**
     * Loads the tags of nodes and their names, in one query: Node::getTags() no longer costs any.
     *
     * @param list<int> $nodeIds
     */
    public function loadTags(array $nodeIds): void
    {
        if ([] === $nodeIds) {
            return;
        }
        $this->createQueryBuilder('n')
            ->addSelect('nt', 'tag', 'tt', 'ttt')
            ->leftJoin('n.nodesTags', 'nt')
            ->leftJoin('nt.tag', 'tag')
            ->leftJoin('tag.translatedTags', 'tt')
            ->leftJoin('tt.translation', 'ttt')
            ->andWhere('n.id IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->getQuery()
            ->getResult();
    }

    /**
     * Number of children (all statuses but deleted) of each parent, inside the scope.
     *
     * @param list<int>       $parentIds
     * @param array<int>|null $scope     ids of the actor's chroot and its descendants, null without chroot
     *
     * @return array<int, int> count by parent id, parents without children omitted
     */
    public function countChildren(array $parentIds, ?array $scope): array
    {
        if ([] === $parentIds) {
            return [];
        }
        $rows = $this->createChildrenQueryBuilder($parentIds, $scope)
            ->select('IDENTITY(n.parent) AS parent', 'COUNT(n.id) AS children')
            ->groupBy('n.parent')
            ->getQuery()
            ->getScalarResult();

        return array_combine(
            array_map(fn (array $row) => (int) $row['parent'], $rows),
            array_map(fn (array $row) => (int) $row['children'], $rows),
        );
    }

    /**
     * First children (all statuses but deleted) of each given parent inside the scope, at most
     * `$perParent` per parent, with their node-sources, sorted by position then id. One ranking
     * query (window function) and one entity query, whatever the number of parents.
     *
     * @param list<int>       $parentIds
     * @param array<int>|null $scope     ids of the actor's chroot and its descendants, null without chroot
     *
     * @return list<Node>
     */
    public function findChildren(array $parentIds, ?array $scope, int $perParent): array
    {
        if ([] === $parentIds) {
            return [];
        }

        // DQL has no window function: rank the children in SQL, then load the first ones.
        $params = ['parents' => $parentIds, 'maxStatus' => NodeStatus::ARCHIVED->value, 'perParent' => $perParent];
        $types = ['parents' => ArrayParameterType::INTEGER, 'maxStatus' => ParameterType::INTEGER, 'perParent' => ParameterType::INTEGER];
        if (null !== $scope) {
            $params['scope'] = array_values($scope);
            $types['scope'] = ArrayParameterType::INTEGER;
        }
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM (
                SELECT n.id, ROW_NUMBER() OVER (PARTITION BY n.parent_node_id ORDER BY n.position, n.id) AS child_rank
                FROM nodes n
                WHERE n.parent_node_id IN (:parents) AND n.status <= :maxStatus'.(null !== $scope ? ' AND n.id IN (:scope)' : '').'
            ) ranked WHERE child_rank <= :perParent',
            $params,
            $types,
        );
        if ([] === $ids) {
            return [];
        }

        /** @var list<Node> $children */
        $children = $this->createQueryBuilder('n')
            ->addSelect('ns', 't')
            ->leftJoin('n.nodeSources', 'ns')
            ->leftJoin('ns.translation', 't')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('ids', array_map(intval(...), $ids))
            ->addOrderBy('n.position', 'ASC')
            ->addOrderBy('n.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $children;
    }

    /**
     * Number of nodes (all statuses but deleted) of each node-type inside the scope, as listed by
     * createAdminListQueryBuilder().
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by node-type name, sorted by name
     */
    public function countByNodeType(?array $scope): array
    {
        return $this->countGroupedBy($this->createAdminListQueryBuilder($scope, false, []), 'n.nodeTypeName');
    }

    /**
     * Number of nodes of each status (deleted excluded) inside the scope.
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by status label, in status order
     */
    public function countByStatus(?array $scope): array
    {
        $counts = [];
        foreach ($this->countGroupedBy($this->createAdminListQueryBuilder($scope, false, []), 'n.status') as $status => $count) {
            $counts[NodeStatus::from((int) $status)->getLabel()] = $count;
        }

        return $counts;
    }

    /**
     * Number of node-sources of each locale, of the nodes (all statuses but deleted) inside the scope.
     *
     * @param array<int>|null $scope ids the count is restricted to (chroot or subtree), null for every node
     *
     * @return array<string, int> count by locale, sorted by locale
     */
    public function countSourcesByLocale(?array $scope): array
    {
        $qb = $this->createAdminListQueryBuilder($scope, false, [])
            ->innerJoin('n.nodeSources', 'ns')
            ->innerJoin('ns.translation', 't');

        return $this->countGroupedBy($qb, 't.locale', 'ns.id');
    }

    /**
     * Node-sources of the given nodes, in `locale` when given, sorted by node id then translation id.
     *
     * @param list<int> $nodeIds
     *
     * @return list<NodesSources>
     */
    public function findSourcesOfNodes(array $nodeIds, ?string $locale): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('ns', 'n', 't')
            ->from(NodesSources::class, 'ns')
            ->innerJoin('ns.node', 'n')
            ->innerJoin('ns.translation', 't')
            ->andWhere('n.id IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->addOrderBy('n.id', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if (null !== $locale) {
            $qb->andWhere('t.locale = :locale')->setParameter('locale', $locale);
        }

        /* @var list<NodesSources> */
        return $qb->getQuery()->getResult();
    }

    /**
     * Node id of the given node-sources, missing ones omitted.
     *
     * @param list<int> $sourceIds
     *
     * @return array<int, int> by node-source id
     */
    public function findNodeIdsOfSources(array $sourceIds): array
    {
        if ([] === $sourceIds) {
            return [];
        }
        /** @var list<array{source: int, node: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('ns.id AS source', 'IDENTITY(ns.node) AS node')
            ->from(NodesSources::class, 'ns')
            ->andWhere('ns.id IN (:sources)')
            ->setParameter('sources', $sourceIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getScalarResult();

        return array_map(intval(...), array_column($rows, 'node', 'source'));
    }

    /**
     * Parent, node-type and shadow flag of the given nodes, missing ones omitted.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, array{parent: int|null, nodeType: string, shadow: bool}> by node id
     */
    public function findParentsAndNodeTypes(array $nodeIds): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $rows = $this->createQueryBuilder('n')
            ->select('n.id AS node', 'IDENTITY(n.parent) AS parent', 'n.nodeTypeName AS nodeType', 'n.shadow AS shadow')
            ->andWhere('n.id IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->getQuery()
            ->getScalarResult();

        $nodes = [];
        foreach ($rows as $row) {
            $nodes[(int) $row['node']] = [
                'parent' => null !== $row['parent'] ? (int) $row['parent'] : null,
                'nodeType' => (string) $row['nodeType'],
                'shadow' => (bool) $row['shadow'],
            ];
        }

        return $nodes;
    }

    /**
     * Stack types (node-types proposed as blocks) of the given nodes.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, list<string>> node-type names by node id
     */
    public function findStackTypeNames(array $nodeIds): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(st.node) AS node', 'st.nodeTypeName AS nodeTypeName')
            ->from(StackType::class, 'st')
            ->andWhere('IDENTITY(st.node) IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->addOrderBy('st.nodeTypeName', 'ASC')
            ->getQuery()
            ->getScalarResult();

        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['node']][] = (string) $row['nodeTypeName'];
        }

        return $names;
    }

    /**
     * Restricts node-source relation rows (`$alias`, e.g. NodesSourcesDocuments) to the readable
     * nodes and viewable fields: joins `$alias.nodeSource` as `{$alias}_ns` and its node as
     * `{$alias}_n`.
     *
     * @param list<int>|null                   $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>>|null $fields viewable field names by node-type name, null for no field restriction
     *
     * @return bool false when nothing is readable
     */
    public function restrictNodeSourceReferrers(QueryBuilder $qb, string $alias, ?array $scope, ?array $fields): bool
    {
        $qb->innerJoin($alias.'.nodeSource', $alias.'_ns')->innerJoin($alias.'_ns.node', $alias.'_n');

        return $this->restrictToNodes($qb, $alias.'_n', $alias.'.fieldName', $scope, $fields);
    }

    /**
     * One page of rows restricted by restrictNodeSourceReferrers(), as `{node, locale, title,
     * field, hotspot, imageCropAlignment}` (the last two null unless the usage overrides those of the
     * document), sorted by node-source then field.
     *
     * @return list<array<string, mixed>>
     */
    public function describeNodeSourceReferrers(QueryBuilder $qb, string $alias, int $offset, int $limit): array
    {
        $qb->innerJoin($alias.'_ns.translation', $alias.'_t')
            ->select($alias.'_n.id AS node', $alias.'_t.locale AS locale', $alias.'_ns.title AS title', $alias.'.fieldName AS field', $alias.'.hotspot AS hotspot', $alias.'.imageCropAlignment AS imageCropAlignment')
            ->addOrderBy($alias.'_ns.id')
            ->addOrderBy($alias.'.fieldName')
            ->addOrderBy($alias.'.position')
            ->addOrderBy($alias.'.id');

        return $this->nodeRows($qb->setFirstResult($offset)->setMaxResults($limit));
    }

    /**
     * Restricts node relation rows (`$alias`, e.g. NodesToNodes, NodesTags) to the readable nodes
     * (and viewable fields): joins the node `$alias.$nodeAssociation` as `{$alias}_n`.
     *
     * @param list<int>|null                   $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>>|null $fields viewable field names by node-type name, null for no field restriction
     *
     * @return bool false when nothing is readable
     */
    public function restrictNodeReferrers(QueryBuilder $qb, string $alias, string $nodeAssociation, ?array $scope, ?array $fields): bool
    {
        $qb->innerJoin($alias.'.'.$nodeAssociation, $alias.'_n');

        return $this->restrictToNodes($qb, $alias.'_n', $alias.'.fieldName', $scope, $fields);
    }

    /**
     * One page of rows restricted by restrictNodeReferrers(), as `{node, nodeName, title}` (title
     * of the default translation) and `field` with `$withField`, sorted by node (then field).
     *
     * @return list<array<string, mixed>>
     */
    public function describeNodeReferrers(QueryBuilder $qb, string $alias, bool $withField, int $offset, int $limit): array
    {
        $this->joinDefaultSource($qb, $alias.'_n', $alias.'_dns')
            ->select($alias.'_n.id AS node', $alias.'_n.nodeName AS nodeName', $alias.'_dns.title AS title')
            ->addOrderBy($alias.'_n.id');
        if ($withField) {
            $qb->addSelect($alias.'.fieldName AS field')->addOrderBy($alias.'.fieldName');
        }
        $qb->addOrderBy($alias.'.id');

        return $this->nodeRows($qb->setFirstResult($offset)->setMaxResults($limit));
    }

    /**
     * Node-sources of a generated node-source class referencing the entity through an association
     * path, as `{node, locale, title}`, sorted by node-source.
     *
     * @param class-string<NodesSources> $sourceClass
     * @param non-empty-list<string>     $path        associations from the node-source to the entity,
     *                                                e.g. `['folderReferences']`, or `['usersProxy', 'user']` through a proxy entity
     * @param list<int>|null             $scope       ids of the readable nodes, null for every node
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findEntityFieldUsage(string $sourceClass, array $path, object $entity, ?array $scope, int $offset, int $limit): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('n.id AS node', 't.locale AS locale', 'ns.title AS title')
            ->from($sourceClass, 'ns')
            ->innerJoin('ns.node', 'n')
            ->innerJoin('ns.translation', 't')
            ->addOrderBy('ns.id');
        $alias = 'ns';
        foreach ($path as $index => $association) {
            $qb->innerJoin($alias.'.'.$association, 'r'.$index);
            $alias = 'r'.$index;
        }
        $qb->andWhere($alias.' = :subject')->setParameter('subject', $entity);

        return $this->usagePage($qb, 'ns.id', $scope, null, $offset, $limit);
    }

    /**
     * Node-sources whose title or one of the given text fields contains `$search` (case
     * insensitive), of the nodes in scope, all statuses but deleted unless `statuses` is given,
     * sorted by node update date (newest first) then node-source id: `{node, nodeSource, locale,
     * title, nodeType, status, matches}`, `matches` being the matching field names (`title`
     * included) of the node-source.
     *
     * @param list<int>|null                                                                         $scope   ids of the readable nodes, null for every node
     * @param array<string, array{class: class-string<NodesSources>, fields: array<string, string>}> $fields  searched fields by node-type name: the
     *                                                                                                        generated node-source class and its property names by field name
     * @param array{nodeTypes?: list<string>, locale?: string, statuses?: list<NodeStatus>}          $filters
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function searchNodesSources(string $search, ?array $scope, array $fields, array $filters, int $offset, int $limit): array
    {
        if ([] === $scope) {
            return [[], 0];
        }
        $em = $this->getEntityManager();
        $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        $qb = $em->createQueryBuilder()
            ->select('ns.id AS nodeSource', 'n.id AS node', 't.locale AS locale', 'ns.title AS title', 'n.nodeTypeName AS nodeType', 'n.status AS status')
            ->addSelect('CASE WHEN LOWER(ns.title) LIKE :search THEN 1 ELSE 0 END AS titleMatch')
            ->from(NodesSources::class, 'ns')
            ->innerJoin('ns.node', 'n')
            ->innerJoin('ns.translation', 't')
            ->setParameter('search', $like)
            ->addOrderBy('n.updatedAt', 'DESC')
            ->addOrderBy('ns.id', 'ASC');

        // Node-type fields belong to the generated node-source classes (joined or single table
        // inheritance, as configured): each node-type's fields are searched through a subquery
        // on its class. Fields missing from the mapping (node-types not regenerated yet) are
        // skipped.
        $matches = ['LOWER(ns.title) LIKE :search'];
        $searched = [];
        foreach ($fields as $nodeType => ['class' => $class, 'fields' => $properties]) {
            $metadata = class_exists($class) ? $em->getClassMetadata($class) : null;
            $properties = array_filter($properties, fn (string $property) => null !== $metadata && $metadata->hasField($property));
            if ([] === $properties) {
                continue;
            }
            $alias = 's'.\count($searched);
            $subquery = $em->createQueryBuilder()
                ->select($alias.'.id')
                ->from($class, $alias)
                ->andWhere(implode(' OR ', array_map(fn (string $property) => \sprintf('LOWER(%s.%s) LIKE :search', $alias, $property), $properties)));
            $matches[] = $qb->expr()->in('ns.id', $subquery->getDQL());
            $searched[$nodeType] = ['class' => $class, 'fields' => $properties];
        }
        $qb->andWhere($qb->expr()->orX(...$matches));

        if (null !== $scope) {
            $qb->andWhere('n.id IN (:scope)')->setParameter('scope', $scope);
        }
        if (isset($filters['statuses'])) {
            $qb->andWhere('n.status IN (:statuses)')
                ->setParameter('statuses', array_map(fn (NodeStatus $status) => $status->value, $filters['statuses']));
        } else {
            $qb->andWhere('n.status <= :maxStatus')->setParameter('maxStatus', NodeStatus::ARCHIVED);
        }
        if (isset($filters['nodeTypes'])) {
            $qb->andWhere('n.nodeTypeName IN (:nodeTypes)')->setParameter('nodeTypes', $filters['nodeTypes']);
        }
        if (isset($filters['locale'])) {
            $qb->andWhere('t.locale = :locale')->setParameter('locale', $filters['locale']);
        }

        $total = (int) (clone $qb)->select('COUNT(ns.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getArrayResult();

        // Matching fields of the page, one query per node-type of the page.
        $fieldMatches = [];
        foreach (array_unique(array_column($rows, 'nodeType')) as $nodeType) {
            if (!isset($searched[$nodeType])) {
                continue;
            }
            $properties = array_values($searched[$nodeType]['fields']);
            $flags = $em->createQueryBuilder()
                ->select('s.id AS id')
                ->from($searched[$nodeType]['class'], 's')
                ->andWhere('s.id IN (:ids)')
                ->setParameter('ids', array_column(array_filter($rows, fn (array $row) => $nodeType === $row['nodeType']), 'nodeSource'))
                ->setParameter('search', $like);
            foreach ($properties as $index => $property) {
                $flags->addSelect(\sprintf('CASE WHEN LOWER(s.%s) LIKE :search THEN 1 ELSE 0 END AS m%d', $property, $index));
            }
            $fieldNames = array_keys($searched[$nodeType]['fields']);
            foreach ($flags->getQuery()->getScalarResult() as $flag) {
                foreach ($properties as $index => $property) {
                    if (1 === (int) $flag['m'.$index]) {
                        $fieldMatches[(int) $flag['id']][] = $fieldNames[$index];
                    }
                }
            }
        }

        return [array_map(fn (array $row) => [
            'node' => (int) $row['node'],
            'nodeSource' => (int) $row['nodeSource'],
            'locale' => $row['locale'],
            'title' => $row['title'],
            'nodeType' => $row['nodeType'],
            'status' => self::statusLabel($row['status']),
            'matches' => [
                ...(1 === (int) $row['titleMatch'] ? ['title'] : []),
                ...($fieldMatches[(int) $row['nodeSource']] ?? []),
            ],
        ], $rows), $total];
    }

    /**
     * Nodes of the scope (all statuses but deleted) without node-source in the translation, or
     * among `$nodeIds`, sorted by id: `{node, nodeName, nodeType, status, title, defaultSource}`, title and
     * node-source id (null without one) of the default translation.
     *
     * @param list<int>|null              $scope     ids of the readable nodes, null for every node
     * @param non-empty-list<string>|null $nodeTypes node-type names, null for every node-type
     * @param list<int>                   $nodeIds   nodes listed even with a node-source in the translation
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findMissingTranslation(?array $scope, ?array $nodeTypes, int $translationId, array $nodeIds, int $offset, int $limit): array
    {
        if ([] === $scope) {
            return [[], 0];
        }
        $sources = $this->getEntityManager()->createQueryBuilder()
            ->select('mns.id')
            ->from(NodesSources::class, 'mns')
            ->andWhere('mns.node = n')
            ->andWhere('IDENTITY(mns.translation) = :translation');
        $qb = $this->createReportQueryBuilder($scope, null !== $nodeTypes ? ['nodeTypes' => $nodeTypes] : [])
            ->addSelect('dns.id AS defaultSource')
            ->setParameter('translation', $translationId);
        if ([] !== $nodeIds) {
            $qb->andWhere('NOT EXISTS ('.$sources->getDQL().') OR n.id IN (:listed)')->setParameter('listed', $nodeIds);
        } else {
            $qb->andWhere('NOT EXISTS ('.$sources->getDQL().')');
        }

        return $this->reportPage($qb, $offset, $limit);
    }

    /**
     * Node-sources of the scope's nodes (all statuses but deleted) in a translation and in the
     * default translation, for the nodes having both, sorted by node, at most `$max`: `{node,
     * nodeType, nodeSource, defaultSource, values, defaultValues}`, `values` being the field values
     * by field name (null when unset). Only the node-types of `$fields` are read; fields the
     * generated class does not map as a column (relations, virtual fields) are skipped.
     *
     * @param list<int>|null                                                                         $scope  ids of the readable nodes, null for every node
     * @param array<string, array{class: class-string<NodesSources>, fields: array<string, string>}> $fields compared fields by node-type name: the
     *                                                                                                       generated node-source class and its property names by field name
     *
     * @return list<array{node: int, nodeType: string, nodeSource: int, defaultSource: int, values: array<string, mixed>, defaultValues: array<string, mixed>}>
     */
    public function findTranslationPairs(?array $scope, array $fields, int $translationId, int $defaultTranslationId, int $max): array
    {
        $candidates = $this->mappedFields($fields);
        if ([] === $scope || [] === $candidates) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->createAdminListQueryBuilder($scope, false, ['nodeTypes' => array_keys($candidates)])
            ->select('n.id AS node', 'n.nodeTypeName AS nodeType', 'ns.id AS nodeSource', 'dns.id AS defaultSource')
            ->innerJoin('n.nodeSources', 'ns', 'WITH', 'IDENTITY(ns.translation) = :translation')
            ->innerJoin('n.nodeSources', 'dns', 'WITH', 'IDENTITY(dns.translation) = :defaultTranslation')
            ->setParameter('translation', $translationId)
            ->setParameter('defaultTranslation', $defaultTranslationId)
            ->setMaxResults($max)
            ->getQuery()
            ->getArrayResult();

        $values = [];
        foreach (array_unique(array_column($rows, 'nodeType')) as $nodeType) {
            $typeRows = array_filter($rows, fn (array $row) => $nodeType === $row['nodeType']);
            $values += $this->findFieldValues($candidates[$nodeType]['class'], $candidates[$nodeType]['fields'], [...array_column($typeRows, 'nodeSource'), ...array_column($typeRows, 'defaultSource')]);
        }

        return array_map(fn (array $row) => [
            'node' => (int) $row['node'],
            'nodeType' => (string) $row['nodeType'],
            'nodeSource' => (int) $row['nodeSource'],
            'defaultSource' => (int) $row['defaultSource'],
            'values' => $values[(int) $row['nodeSource']] ?? [],
            'defaultValues' => $values[(int) $row['defaultSource']] ?? [],
        ], $rows);
    }

    /**
     * Published nodes of the scope whose parent, inside the scope too, is not published (any
     * other status, deleted included), sorted by id: `{node, nodeName, nodeType, status, title, parent,
     * parentStatus}`, title of the default translation.
     *
     * @param list<int>|null              $scope     ids of the readable nodes, null for every node
     * @param non-empty-list<string>|null $nodeTypes node-type names of the published nodes, null for every node-type
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findPublishedUnderUnpublishedParent(?array $scope, ?array $nodeTypes, int $offset, int $limit): array
    {
        if ([] === $scope) {
            return [[], 0];
        }
        $filters = ['statuses' => [NodeStatus::PUBLISHED]];
        if (null !== $nodeTypes) {
            $filters['nodeTypes'] = $nodeTypes;
        }
        $qb = $this->createReportQueryBuilder($scope, $filters)
            ->addSelect('p.id AS parent', 'p.status AS parentStatus')
            ->innerJoin('n.parent', 'p')
            ->andWhere('p.status <> :parentStatus')
            ->setParameter('parentStatus', NodeStatus::PUBLISHED);
        if (null !== $scope) {
            // A parent outside the actor's scope (the chroot's) is not revealed.
            $qb->andWhere('p.id IN (:scope)');
        }

        return $this->reportPage($qb, $offset, $limit);
    }

    /**
     * Nodes of the scope (all statuses but deleted) of the given node-types whose node-type is not
     * proposed by their parent, inside the scope too, sorted by id: `{node, nodeName, nodeType, status,
     * title, parent, parentStatus, parentNodeType}`, title of the default translation. A parent
     * proposes the defaults of its node-type (`$proposed`) then its stack types; a parent proposing
     * nothing is not checked (kept in line with ProposedChildTypes).
     *
     * @param list<int>|null              $scope     ids of the readable nodes, null for every node
     * @param list<string>                $nodeTypes node-type names of the checked nodes
     * @param array<string, list<string>> $proposed  non-empty proposed node-type names by parent node-type name
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findUnproposedChildren(?array $scope, array $nodeTypes, array $proposed, int $offset, int $limit): array
    {
        if ([] === $scope || [] === $nodeTypes) {
            return [[], 0];
        }
        $stackTypes = fn (string $alias) => $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY('.$alias.'.node)')
            ->from(StackType::class, $alias)
            ->andWhere('IDENTITY('.$alias.'.node) = p.id');
        $qb = $this->createReportQueryBuilder($scope, ['nodeTypes' => $nodeTypes])
            ->addSelect('p.id AS parent', 'p.status AS parentStatus', 'p.nodeTypeName AS parentNodeType')
            ->innerJoin('n.parent', 'p')
            ->andWhere('NOT EXISTS ('.$stackTypes('st')->andWhere('st.nodeTypeName = n.nodeTypeName')->getDQL().')');
        // Parents proposing node-types by their node-type, or by their stack types only.
        $conditions = [];
        foreach (array_keys($proposed) as $index => $parentType) {
            $conditions[] = \sprintf('(p.nodeTypeName = :parentType%1$d AND n.nodeTypeName NOT IN (:proposed%1$d))', $index);
            $qb->setParameter('parentType'.$index, $parentType)->setParameter('proposed'.$index, $proposed[$parentType]);
        }
        $stacked = 'EXISTS ('.$stackTypes('pst')->getDQL().')';
        if ([] !== $proposed) {
            $stacked = 'p.nodeTypeName NOT IN (:proposingTypes) AND '.$stacked;
            $qb->setParameter('proposingTypes', array_keys($proposed));
        }
        $qb->andWhere($qb->expr()->orX(...$conditions, ...[$stacked]));
        if (null !== $scope) {
            // A parent outside the actor's scope (the chroot's) is not revealed.
            $qb->andWhere('p.id IN (:scope)');
        }

        return $this->reportPage($qb, $offset, $limit);
    }

    /**
     * Node-sources of the scope (all statuses but deleted) failing a constraint of their
     * node-type fields, sorted by node then node-source: `{node, nodeSource, locale, title,
     * nodeType, status, fields}`, `fields` naming the failing fields in the given order.
     *
     * A field fails with less than `min` values (`min` of 1: null, blank text, empty JSON value,
     * unchecked boolean or no relation) or more than `max` relations (documents, nodes, custom
     * forms and many-to-many fields). Fields the generated class does not map (node-types not
     * regenerated yet) are skipped.
     *
     * @param list<int>|null                                                                                                                                    $scope       ids of the readable nodes, null for every node
     * @param array<string, array{class: class-string<NodesSources>, fields: array<string, array{property: string, type: FieldType, min: int, max: int|null}>}> $constraints checked fields by node-type name: the generated
     *                                                                                                                                                                       node-source class, and the property, type and value bounds by field name
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findSourcesFailingFieldConstraints(?array $scope, array $constraints, ?int $translationId, int $offset, int $limit): array
    {
        if ([] === $scope) {
            return [[], 0];
        }
        $em = $this->getEntityManager();

        // Failing conditions of each field, on the alias of its node-type's generated class.
        $conditions = [];
        $countIndex = 0;
        foreach ($constraints as $nodeType => ['class' => $class, 'fields' => $fields]) {
            if (!class_exists($class)) {
                continue;
            }
            $metadata = $em->getClassMetadata($class);
            $alias = 's'.\count($conditions);
            foreach ($fields as $name => $field) {
                $condition = $this->fieldFailureCondition($metadata, $alias, 'c'.$countIndex++, $name, $field);
                if (null !== $condition) {
                    $conditions[$nodeType] ??= ['class' => $class, 'alias' => $alias, 'fields' => []];
                    $conditions[$nodeType]['fields'][$name] = $condition;
                }
            }
        }
        if ([] === $conditions) {
            return [[], 0];
        }

        $qb = $this->createSourceReportQueryBuilder($scope, [], $translationId);
        $qb->andWhere($qb->expr()->orX(...array_map(
            fn (array $type) => $qb->expr()->in('ns.id', \sprintf('SELECT %1$s.id FROM %2$s %1$s WHERE (%3$s)', $type['alias'], $type['class'], implode(') OR (', $type['fields']))),
            array_values($conditions),
        )));
        [$rows, $total] = $this->reportPage($qb, $offset, $limit, 'ns.id');

        // Failing fields of the page, one query per node-type of the page.
        $failing = [];
        foreach (array_unique(array_column($rows, 'nodeType')) as $nodeType) {
            ['class' => $class, 'alias' => $alias, 'fields' => $fields] = $conditions[$nodeType];
            $flags = $em->createQueryBuilder()
                ->select($alias.'.id AS id')
                ->from($class, $alias)
                ->andWhere($alias.'.id IN (:ids)')
                ->setParameter('ids', array_column(array_filter($rows, fn (array $row) => $nodeType === $row['nodeType']), 'nodeSource'));
            foreach (array_values($fields) as $index => $condition) {
                $flags->addSelect(\sprintf('CASE WHEN (%s) THEN 1 ELSE 0 END AS f%d', $condition, $index));
            }
            $names = array_keys($fields);
            foreach ($flags->getQuery()->getScalarResult() as $flag) {
                foreach ($names as $index => $name) {
                    if (1 === (int) $flag['f'.$index]) {
                        $failing[(int) $flag['id']][] = $name;
                    }
                }
            }
        }

        return [array_map(fn (array $row) => [...$row, 'fields' => $failing[$row['nodeSource']] ?? []], $rows), $total];
    }

    /**
     * Published node-sources of the scope, of the node-types, open to search engines (`noIndex`
     * off), without effective meta title or meta-description, sorted by node then node-source:
     * `{node, nodeSource, locale, title, nodeType, status, metaTitleMissing, metaDescriptionMissing}`.
     *
     * As NodesSourcesHead: an empty meta title falls back on the title; an empty meta-description
     * on the field flagged `metaDescriptionFallback`, and the result is only used beyond 20
     * characters (a short meta-description does not fall back).
     *
     * @param list<int>|null                                                            $scope     ids of the readable nodes, null for every node
     * @param non-empty-list<string>                                                    $nodeTypes node-type names
     * @param array<string, array{class: class-string<NodesSources>, property: string}> $fallbacks meta-description fallback field by node-type name:
     *                                                                                             the generated node-source class and the field property
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findSourcesMissingSeoMetadata(?array $scope, array $nodeTypes, array $fallbacks, ?int $translationId, int $offset, int $limit): array
    {
        if ([] === $scope) {
            return [[], 0];
        }
        $titleMissing = "ns.metaTitle = '' AND (ns.title IS NULL OR TRIM(ns.title) = '')";
        // Subquery aliases are prefixed: the condition is used twice in the query.
        $descriptionMissing = fn (string $prefix) => $this->metaDescriptionMissingDql('ns', $prefix, $fallbacks);

        $qb = $this->createSourceReportQueryBuilder($scope, ['statuses' => [NodeStatus::PUBLISHED], 'nodeTypes' => $nodeTypes], $translationId)
            ->addSelect(\sprintf('CASE WHEN %s THEN 1 ELSE 0 END AS metaTitleMissing', $titleMissing))
            ->addSelect(\sprintf('CASE WHEN %s THEN 1 ELSE 0 END AS metaDescriptionMissing', $descriptionMissing('fs')))
            ->andWhere('ns.noIndex = false')
            ->andWhere(\sprintf('(%s) OR (%s)', $titleMissing, $descriptionMissing('fw')));
        [$rows, $total] = $this->reportPage($qb, $offset, $limit, 'ns.id');

        return [array_map(fn (array $row) => [
            ...$row,
            'metaTitleMissing' => 1 === (int) $row['metaTitleMissing'],
            'metaDescriptionMissing' => 1 === (int) $row['metaDescriptionMissing'],
        ], $rows), $total];
    }

    /**
     * References of a `nodes` field of the scope's nodes (all statuses but deleted) to a node of
     * the scope that is deleted, or not published while the referencing node is, sorted by node,
     * field, position then reference: `{node, nodeType, status, title, field, target,
     * targetStatus}`, title of the default translation. A target outside the scope is neither
     * listed nor counted.
     *
     * @param list<int>|null              $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>> $fields viewable `nodes` field names by node-type name
     *
     * @return array{list<array<string, mixed>>, int} a page and the total
     */
    public function findBrokenNodeReferences(?array $scope, array $fields, int $offset, int $limit): array
    {
        $qb = $this->joinDefaultSource($this->getEntityManager()->createQueryBuilder()
            ->select('n.id AS node', 'n.nodeTypeName AS nodeType', 'n.status AS status', 'dns.title AS title', 'u.fieldName AS field', 'r.id AS target', 'r.status AS targetStatus')
            ->from(NodesToNodes::class, 'u')
            ->innerJoin('u.nodeA', 'n')
            ->innerJoin('u.nodeB', 'r'))
            ->andWhere('n.status <= :maxStatus')
            ->andWhere('r.status = :deleted OR (n.status = :published AND r.status <> :published)')
            ->setParameter('maxStatus', NodeStatus::ARCHIVED)
            ->setParameter('deleted', NodeStatus::DELETED)
            ->setParameter('published', NodeStatus::PUBLISHED)
            ->addOrderBy('n.id')
            ->addOrderBy('u.fieldName')
            ->addOrderBy('u.position')
            ->addOrderBy('u.id');
        if (null !== $scope) {
            // A target outside the actor's scope is not revealed (usagePage() binds :scope).
            $qb->andWhere('r.id IN (:scope)');
        }
        [$rows, $total] = $this->usagePage($qb, 'u.id', $scope, $fields, $offset, $limit);

        return [array_map(fn (array $row) => [
            ...$row,
            'status' => self::statusLabel($row['status']),
            'target' => (int) $row['target'],
            'targetStatus' => self::statusLabel($row['targetStatus']),
        ], $rows), $total];
    }

    /**
     * Node-sources of the scope's nodes (all statuses but deleted, unless `$withDeleted`) whose
     * Markdown fields match the LIKE patterns: in one field, one pattern of each set (e.g.
     * MARKDOWN_LINK_PATTERNS: a root-relative link `](/` or `]: /`), sorted by node then
     * node-source, at most `$max`: `{node, nodeSource, locale, title, nodeType, status, values}`,
     * `values` being the field values by field name. Fields the generated class does not map are
     * skipped.
     *
     * @param list<int>|null                                                                         $scope    ids of the readable nodes, null for every node
     * @param array<string, array{class: class-string<NodesSources>, fields: array<string, string>}> $fields   Markdown fields by node-type name: the
     *                                                                                                         generated node-source class and its property names by field name
     * @param non-empty-list<non-empty-list<string>>                                                 $patterns sets of LIKE patterns, all matched by one field
     *
     * @return list<array<string, mixed>>
     */
    public function findSourcesWithMarkdownLinks(?array $scope, array $fields, array $patterns, ?int $translationId, bool $withDeleted, int $max): array
    {
        $candidates = $this->mappedFields($fields);
        if ([] === $scope || [] === $candidates) {
            return [];
        }

        $qb = $this->createSourceReportQueryBuilder($scope, $withDeleted ? ['statuses' => NodeStatus::cases()] : [], $translationId)
            ->setMaxResults($max);
        foreach ($patterns as $set => $setPatterns) {
            foreach ($setPatterns as $index => $pattern) {
                $qb->setParameter(\sprintf('markdownPattern%d_%d', $set, $index), $pattern);
            }
        }
        // `(f LIKE p0_0 OR f LIKE p0_1 …) AND (f LIKE p1_0 OR …)`, for one field `f`.
        $matches = fn (string $field) => implode(' AND ', array_map(
            fn (array $setPatterns, int $set) => '('.implode(' OR ', array_map(fn (int $index) => \sprintf('%s LIKE :markdownPattern%d_%d', $field, $set, $index), array_keys($setPatterns))).')',
            $patterns,
            array_keys($patterns),
        ));
        $qb->andWhere($qb->expr()->orX(...array_map(
            fn (array $type, int $alias) => $qb->expr()->in('ns.id', \sprintf(
                'SELECT m%1$d.id FROM %2$s m%1$d WHERE %3$s',
                $alias,
                $type['class'],
                implode(' OR ', array_map(fn (string $property) => '('.$matches(\sprintf('m%d.%s', $alias, $property)).')', array_values($type['fields']))),
            )),
            array_values($candidates),
            array_keys(array_values($candidates)),
        )));
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        // Field values, one query per node-type of the candidates.
        $values = [];
        foreach (array_unique(array_column($rows, 'nodeType')) as $nodeType) {
            $values += $this->findFieldValues(
                $candidates[$nodeType]['class'],
                $candidates[$nodeType]['fields'],
                array_column(array_filter($rows, fn (array $row) => $nodeType === $row['nodeType']), 'nodeSource'),
            );
        }

        return array_map(fn (array $row) => [
            ...$row,
            'node' => (int) $row['node'],
            'nodeSource' => (int) $row['nodeSource'],
            'status' => self::statusLabel($row['status']),
            'values' => array_filter($values[(int) $row['nodeSource']] ?? [], is_string(...)),
        ], $rows);
    }

    /**
     * Nodes a public path identifier may designate, as NodesSourcesRepository::findOneByIdentifierAndTranslation()
     * resolves it, whatever their status: by URL alias (`aliases`: `{node, status}` by alias), or by
     * node name (`names`: `{node, status, locales}` by node name, `locales` of its node-sources).
     *
     * @param list<string> $identifiers lowercase identifiers
     *
     * @return array{aliases: array<string, array{node: int, status: NodeStatus}>, names: array<string, array{node: int, status: NodeStatus, locales: list<string>}>}
     */
    public function findPathTargets(array $identifiers): array
    {
        $targets = ['aliases' => [], 'names' => []];
        if ([] === $identifiers) {
            return $targets;
        }
        $em = $this->getEntityManager();
        $aliases = $em->createQueryBuilder()
            ->select('ua.alias AS alias', 'n.id AS node', 'n.status AS status')
            ->from(UrlAlias::class, 'ua')
            ->innerJoin('ua.nodeSource', 'ns')
            ->innerJoin('ns.node', 'n')
            ->andWhere('ua.alias IN (:identifiers)')
            ->setParameter('identifiers', $identifiers)
            ->getQuery()
            ->getScalarResult();
        foreach ($aliases as $row) {
            $targets['aliases'][mb_strtolower((string) $row['alias'])] = ['node' => (int) $row['node'], 'status' => self::status($row['status'])];
        }
        $names = $this->createQueryBuilder('n')
            ->select('n.nodeName AS nodeName', 'n.id AS node', 'n.status AS status', 't.locale AS locale')
            ->leftJoin('n.nodeSources', 'ns')
            ->leftJoin('ns.translation', 't')
            ->andWhere('n.nodeName IN (:identifiers)')
            ->setParameter('identifiers', $identifiers)
            ->getQuery()
            ->getScalarResult();
        foreach ($names as $row) {
            $name = mb_strtolower((string) $row['nodeName']);
            $targets['names'][$name] ??= ['node' => (int) $row['node'], 'status' => self::status($row['status']), 'locales' => []];
            if (null !== $row['locale']) {
                $targets['names'][$name]['locales'][] = (string) $row['locale'];
            }
        }

        return $targets;
    }

    /**
     * URL aliases of the node-sources of the node, sorted.
     *
     * @return list<string>
     */
    public function findNodeUrlAliases(int $nodeId): array
    {
        return array_values(array_map(strval(...), $this->getEntityManager()->createQueryBuilder()
            ->select('ua.alias')
            ->from(UrlAlias::class, 'ua')
            ->innerJoin('ua.nodeSource', 'ns')
            ->andWhere('IDENTITY(ns.node) = :node')
            ->setParameter('node', $nodeId)
            ->addOrderBy('ua.alias', 'ASC')
            ->addOrderBy('ua.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()));
    }

    /**
     * Locales of the node-sources of each node.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, list<string>> sorted locales by node id, nodes without node-source omitted
     */
    public function findSourceLocales(array $nodeIds): array
    {
        if ([] === $nodeIds) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(ns.node) AS node', 't.locale AS locale')
            ->from(NodesSources::class, 'ns')
            ->innerJoin('ns.translation', 't')
            ->andWhere('IDENTITY(ns.node) IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->addOrderBy('t.locale', 'ASC')
            ->getQuery()
            ->getScalarResult();

        $locales = [];
        foreach ($rows as $row) {
            $locales[(int) $row['node']][] = (string) $row['locale'];
        }

        return $locales;
    }

    /**
     * The fields the generated node-source classes map as a column.
     *
     * @param array<string, array{class: class-string<NodesSources>, fields: array<string, string>}> $fields
     *
     * @return array<string, array{class: class-string<NodesSources>, fields: non-empty-array<string, string>}>
     */
    private function mappedFields(array $fields): array
    {
        $mapped = [];
        foreach ($fields as $nodeType => ['class' => $class, 'fields' => $properties]) {
            $metadata = class_exists($class) ? $this->getEntityManager()->getClassMetadata($class) : null;
            $properties = array_filter($properties, fn (string $property) => null !== $metadata && $metadata->hasField($property));
            if ([] !== $properties) {
                $mapped[$nodeType] = ['class' => $class, 'fields' => $properties];
            }
        }

        return $mapped;
    }

    /**
     * Column values of node-sources of a generated class.
     *
     * @param class-string<NodesSources> $class
     * @param array<string, string>      $properties property names by field name
     * @param list<mixed>                $ids        node-source ids
     *
     * @return array<int, array<string, mixed>> values by field name, by node-source id
     */
    private function findFieldValues(string $class, array $properties, array $ids): array
    {
        $select = $this->getEntityManager()->createQueryBuilder()
            ->select('s.id AS id')
            ->from($class, 's')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $ids);
        foreach (array_values($properties) as $index => $property) {
            $select->addSelect(\sprintf('s.%s AS v%d', $property, $index));
        }
        $names = array_keys($properties);
        $values = [];
        foreach ($select->getQuery()->getScalarResult() as $value) {
            foreach ($names as $index => $name) {
                $values[(int) $value['id']][$name] = $value['v'.$index];
            }
        }

        return $values;
    }

    /**
     * Report rows `{node, nodeName, nodeType, status, title}` of the nodes listed by
     * createAdminListQueryBuilder(), title of the default translation.
     *
     * @param array<int>|null                                              $scope
     * @param array{nodeTypes?: list<string>, statuses?: list<NodeStatus>} $filters
     */
    private function createReportQueryBuilder(?array $scope, array $filters): QueryBuilder
    {
        return $this->joinDefaultSource($this->createAdminListQueryBuilder($scope, false, $filters))
            ->select('n.id AS node', 'n.nodeName AS nodeName', 'n.nodeTypeName AS nodeType', 'n.status AS status', 'dns.title AS title');
    }

    /**
     * Report rows `{node, nodeSource, locale, title, nodeType, status}` of the node-sources of the
     * nodes listed by createAdminListQueryBuilder(), sorted by node then node-source.
     *
     * @param array<int>|null                                              $scope
     * @param array{nodeTypes?: list<string>, statuses?: list<NodeStatus>} $filters
     * @param int|null                                                     $translationId only the node-sources of this translation
     */
    private function createSourceReportQueryBuilder(?array $scope, array $filters, ?int $translationId): QueryBuilder
    {
        $qb = $this->createAdminListQueryBuilder($scope, false, $filters)
            ->select('n.id AS node', 'ns.id AS nodeSource', 't.locale AS locale', 'ns.title AS title', 'n.nodeTypeName AS nodeType', 'n.status AS status')
            ->innerJoin('n.nodeSources', 'ns')
            ->innerJoin('ns.translation', 't')
            ->addOrderBy('ns.id', 'ASC');
        if (null !== $translationId) {
            $qb->andWhere('IDENTITY(ns.translation) = :translation')->setParameter('translation', $translationId);
        }

        return $qb;
    }

    /**
     * DQL condition of a failing field of the generated node-source `$alias`, null when the field
     * cannot fail or is not mapped.
     *
     * @param ClassMetadata<object>                                             $metadata
     * @param string                                                            $countAlias alias of the relation subquery
     * @param array{property: string, type: FieldType, min: int, max: int|null} $field
     */
    private function fieldFailureCondition(ClassMetadata $metadata, string $alias, string $countAlias, string $name, array $field): ?string
    {
        ['property' => $property, 'type' => $type, 'min' => $min, 'max' => $max] = $field;
        // Field names are variablized (no quote), the literal is escaped all the same.
        $relationCount = fn (string $class, string $owner) => \sprintf(
            "(SELECT COUNT(%1\$s.id) FROM %2\$s %1\$s WHERE IDENTITY(%1\$s.%3\$s) = %4\$s AND %1\$s.fieldName = '%5\$s')",
            $countAlias,
            $class,
            $owner,
            'nodeSource' === $owner ? $alias.'.id' : 'IDENTITY('.$alias.'.node)',
            str_replace("'", "''", $name),
        );
        // Many-to-many fields with a proxy entity are mapped as `{property}Proxy`.
        $collection = array_values(array_filter([$property, $property.'Proxy'], fn (string $association) => $metadata->hasAssociation($association) && $metadata->isCollectionValuedAssociation($association)))[0] ?? null;
        $count = match (true) {
            FieldType::DOCUMENTS_T === $type => $relationCount(NodesSourcesDocuments::class, 'nodeSource'),
            FieldType::NODES_T === $type => $relationCount(NodesToNodes::class, 'nodeA'),
            FieldType::CUSTOM_FORMS_T === $type => $relationCount(NodesCustomForms::class, 'node'),
            null !== $collection => \sprintf('SIZE(%s.%s)', $alias, $collection),
            default => null,
        };
        if (null !== $count) {
            $conditions = array_filter([$min > 0 ? $count.' < '.$min : null, null !== $max ? $count.' > '.$max : null]);

            return [] !== $conditions ? implode(' OR ', $conditions) : null;
        }
        if ($min < 1) {
            return null;
        }
        $path = $alias.'.'.$property;
        if ($metadata->hasAssociation($property)) {
            // Many-to-one.
            return $path.' IS NULL';
        }
        if (!$metadata->hasField($property)) {
            return null;
        }

        return match ($metadata->getTypeOfField($property)) {
            'boolean' => $path.' = false',
            'string', 'text' => \sprintf("%1\$s IS NULL OR TRIM(%1\$s) = ''", $path),
            // ponytail: an empty JSON list or object is 2 characters long; JSON_LENGTH() is no DQL function.
            'json' => \sprintf('%1$s IS NULL OR LENGTH(%1$s) <= 2', $path),
            default => $path.' IS NULL',
        };
    }

    /**
     * Counts the nodes (or `$counted`) of a report query, then fetches one page of them.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    private function reportPage(QueryBuilder $qb, int $offset, int $limit, string $counted = 'n.id'): array
    {
        $total = (int) (clone $qb)->select('COUNT('.$counted.')')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getArrayResult();

        return [array_map(fn (array $row) => [
            ...$row,
            'node' => (int) $row['node'],
            ...(\array_key_exists('nodeSource', $row) ? ['nodeSource' => (int) $row['nodeSource']] : []),
            'status' => self::statusLabel($row['status']),
            ...(\array_key_exists('parent', $row) ? ['parent' => (int) $row['parent'], 'parentStatus' => self::statusLabel($row['parentStatus'])] : []),
        ], $rows), $total];
    }

    private static function statusLabel(mixed $status): string
    {
        return self::status($status)->getLabel();
    }

    private static function status(mixed $status): NodeStatus
    {
        return $status instanceof NodeStatus ? $status : NodeStatus::from((int) $status);
    }

    /**
     * Joins the node-source `dns` of the default translation of the node `n`, if any.
     */
    private function joinDefaultSource(QueryBuilder $qb, string $node = 'n', string $source = 'dns'): QueryBuilder
    {
        $defaultTranslation = $this->getEntityManager()->createQueryBuilder()
            ->select($source.'_dt.id')
            ->from(Translation::class, $source.'_dt')
            ->andWhere($source.'_dt.defaultTranslation = true');

        return $qb->leftJoin($node.'.nodeSources', $source, 'WITH', \sprintf('IDENTITY(%s.translation) IN (%s)', $source, $defaultTranslation->getDQL()));
    }

    /**
     * Counts the rows of a usage query restricted to the readable nodes `n` (and to the viewable
     * fields of the relation `u`), then fetches one page of them.
     *
     * @param list<int>|null                   $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>>|null $fields viewable field names by node-type name, null for no field restriction
     *
     * @return array{list<array<string, mixed>>, int}
     */
    private function usagePage(QueryBuilder $qb, string $counted, ?array $scope, ?array $fields, int $offset, int $limit): array
    {
        if (!$this->restrictToNodes($qb, 'n', 'u.fieldName', $scope, $fields)) {
            return [[], 0];
        }

        $total = (int) (clone $qb)->select('COUNT('.$counted.')')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }

        return [$this->nodeRows($qb->setFirstResult($offset)->setMaxResults($limit)), $total];
    }

    /**
     * Restricts the query to the readable nodes `$node` and, with `$fields`, to the viewable
     * fields `$field` (field name of the relation). Binds `:scope` (findBrokenNodeReferences() uses
     * it too).
     *
     * @param list<int>|null                   $scope  ids of the readable nodes, null for every node
     * @param array<string, list<string>>|null $fields viewable field names by node-type name, null for no field restriction
     *
     * @return bool false when nothing is readable (the query is then left unrestricted)
     */
    private function restrictToNodes(QueryBuilder $qb, string $node, string $field, ?array $scope, ?array $fields): bool
    {
        if ([] === $scope || [] === $fields) {
            return false;
        }
        if (null !== $scope) {
            $qb->andWhere($node.'.id IN (:scope)')->setParameter('scope', $scope);
        }
        if (null !== $fields) {
            $conditions = [];
            foreach (array_keys($fields) as $index => $nodeType) {
                $conditions[] = \sprintf('(%1$s.nodeTypeName = :usageNodeType%2$d AND %3$s IN (:usageFields%2$d))', $node, $index, $field);
                $qb->setParameter('usageNodeType'.$index, $nodeType)->setParameter('usageFields'.$index, $fields[$nodeType]);
            }
            $qb->andWhere($qb->expr()->orX(...$conditions));
        }

        return true;
    }

    /**
     * Rows of a usage query, `node` first as an integer.
     *
     * @return list<array<string, mixed>>
     */
    private function nodeRows(QueryBuilder $qb): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_map(fn (array $row) => ['node' => (int) $row['node'], ...array_diff_key($row, ['node' => true])], $rows);
    }

    /**
     * @return array<string, int> count by value of `$group`, sorted by value
     */
    private function countGroupedBy(QueryBuilder $qb, string $group, string $counted = 'n.id'): array
    {
        $rows = $qb->resetDQLPart('orderBy')
            ->select($group.' AS grouped', 'COUNT('.$counted.') AS total')
            ->groupBy($group)
            ->orderBy($group, 'ASC')
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $value = $row['grouped'] instanceof \BackedEnum ? $row['grouped']->value : $row['grouped'];
            $counts[(string) $value] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<int>       $parentIds
     * @param array<int>|null $scope
     */
    private function createChildrenQueryBuilder(array $parentIds, ?array $scope): QueryBuilder
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('IDENTITY(n.parent) IN (:parents)')
            ->andWhere('n.status <= :maxStatus')
            ->setParameter('parents', $parentIds)
            ->setParameter('maxStatus', NodeStatus::ARCHIVED);
        if (null !== $scope) {
            $qb->andWhere('n.id IN (:scope)')->setParameter('scope', $scope);
        }

        return $qb;
    }
}
