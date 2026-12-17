<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Doctrine\Event\QueryBuilder\QueryBuilderNodesSourcesApplyEvent;
use RZ\Roadiz\CoreBundle\Doctrine\Event\QueryBuilder\QueryBuilderNodesSourcesBuildEvent;
use RZ\Roadiz\CoreBundle\Doctrine\Event\QueryNodesSourcesEvent;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\SimpleQueryBuilder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Exception\SolrServerNotAvailableException;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandlerInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\SearchResultsInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\SolrSearchResultItem;
use RZ\Roadiz\CoreBundle\SearchEngine\SolrSearchResults;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * EntityRepository that implements search engine query with Solr.
 *
 * @template T of NodesSources
 * @extends StatusAwareRepository<T|NodesSources>
 * @template-extends StatusAwareRepository<T|NodesSources>
 */
class NodesSourcesRepository extends StatusAwareRepository
{
    private ?NodeSourceSearchHandlerInterface $nodeSourceSearchHandler;
    /**
     * Setter-injected: generated node-type repositories forward a fixed constructor call.
     */
    private ?RealmResolverInterface $realmResolver = null;
    private ?RequestStack $requestStack = null;

    /**
     * @param ManagerRegistry $registry
     * @param PreviewResolverInterface $previewResolver
     * @param EventDispatcherInterface $dispatcher
     * @param Security $security
     * @param NodeSourceSearchHandlerInterface|null $nodeSourceSearchHandler
     */
    public function __construct(
        ManagerRegistry $registry,
        PreviewResolverInterface $previewResolver,
        EventDispatcherInterface $dispatcher,
        Security $security,
        ?NodeSourceSearchHandlerInterface $nodeSourceSearchHandler
    ) {
        parent::__construct($registry, NodesSources::class, $previewResolver, $dispatcher, $security);
        $this->nodeSourceSearchHandler = $nodeSourceSearchHandler;
    }

    #[Required]
    public function setRealmResolver(RealmResolverInterface $realmResolver): void
    {
        $this->realmResolver = $realmResolver;
    }

    #[Required]
    public function setRequestStack(RequestStack $requestStack): void
    {
        $this->requestStack = $requestStack;
    }

    /**
     * Keeps the given node-source ids that realms let the current user read, with the
     * same rules as NodesSourcesRealmExtension: nodes gated by a DENY realm the user is
     * not granted, and blocks of nodes gated by such a HIDE_BLOCKS realm, are left out.
     * Publication status is not checked.
     *
     * @param array<int|string> $ids
     *
     * @return array<int>
     */
    public function findIdsNotDeniedByRealms(array $ids): array
    {
        $realmIds = [] === $ids ? null : $this->getDeniedRealmIds(false);
        if (null === $realmIds) {
            return array_map(intval(...), $ids);
        }

        $qb = $this->createQueryBuilder(self::NODESSOURCES_ALIAS);
        $qb->select(self::NODESSOURCES_ALIAS . '.id')
            ->andWhere($qb->expr()->in(self::NODESSOURCES_ALIAS . '.id', ':ids'))
            ->setParameter('ids', $ids);
        $this->applyDeniedRealms($qb, 'IDENTITY(' . self::NODESSOURCES_ALIAS . '.node)', $realmIds);

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * Keeps the given node-source ids with the same realm rules as findBy() and findOneBy()
     * (see filterByDeniedRealms()): unlike findIdsNotDeniedByRealms(), back-end users are not
     * filtered, so that parents read in the back office stay visible. Publication status is
     * not checked.
     *
     * @param array<int|string> $ids
     *
     * @return array<int>
     */
    public function findIdsNotFilteredByRealms(array $ids): array
    {
        $realmIds = [] === $ids ? null : $this->getDeniedRealmIds(true);
        if (null === $realmIds) {
            return array_map(intval(...), $ids);
        }

        $qb = $this->createQueryBuilder(self::NODESSOURCES_ALIAS);
        $qb->select(self::NODESSOURCES_ALIAS . '.id')
            ->andWhere($qb->expr()->in(self::NODESSOURCES_ALIAS . '.id', ':ids'))
            ->setParameter('ids', $ids);
        $this->applyDeniedRealms($qb, 'IDENTITY(' . self::NODESSOURCES_ALIAS . '.node)', $realmIds);

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * Excludes node-sources gated by a DENY realm the current user is not granted, and
     * blocks (non-reachable node-types) of nodes gated by such a HIDE_BLOCKS realm, so that
     * findBy/findOneBy/countBy and every other read path (tree walkers, attribute values…)
     * offer the same protection as the API Platform endpoints.
     *
     * Skipped for back-end users (not for preview tokens, handed to front-ends): realms gate
     * public delivery, not back-office edition. Skipped too when the repository displays all
     * node statuses, for system reads, and outside of any HTTP request (console commands,
     * Messenger workers), which carry no token and would be denied every realm.
     *
     * @param string $nodeIdExpression DQL expression of the node id to check, the node alias joined
     *                                 by alterQueryBuilderWithAuthorizationChecker() by default
     */
    public function filterByDeniedRealms(QueryBuilder $qb, string $nodeIdExpression = self::NODE_ALIAS . '.id'): void
    {
        $realmIds = $this->getDeniedRealmIds(true);
        if (null !== $realmIds) {
            $this->applyDeniedRealms($qb, $nodeIdExpression, $realmIds);
        }
    }

    /**
     * DENY and HIDE_BLOCKS realm ids denied to the current user, or null when the realm
     * filter adds no condition, so that callers can skip their query. Only reads cached
     * realm decisions.
     *
     * @param bool $skipBackendUsers Rules of filterByDeniedRealms(): no filter for back-end
     *                               users (except preview tokens), when all statuses are displayed
     *                               nor outside of any HTTP request
     *
     * @return array{0: array<int|string|null>, 1: array<int|string|null>}|null
     */
    private function getDeniedRealmIds(bool $skipBackendUsers): ?array
    {
        if (null === $this->realmResolver) {
            return null;
        }
        if (
            $skipBackendUsers
            && (
                true === $this->isDisplayingAllNodesStatuses()
                // An anonymous visitor has no token either: only a missing main request means a system read.
                || (null !== $this->requestStack && null === $this->requestStack->getMainRequest())
                || (
                    $this->security->isGranted('ROLE_BACKEND_USER')
                    && !PreviewUser::isPreviewToken($this->security->getToken())
                )
            )
        ) {
            return null;
        }

        $deniedRealmIds = [];
        $hidingBlocksRealmIds = [];
        foreach ($this->realmResolver->getDeniedRealms() as $realm) {
            if (RealmInterface::BEHAVIOUR_DENY === $realm->getBehaviour()) {
                $deniedRealmIds[] = $realm->getId();
            } elseif (RealmInterface::BEHAVIOUR_HIDE_BLOCKS === $realm->getBehaviour()) {
                $hidingBlocksRealmIds[] = $realm->getId();
            }
        }

        return [] === $deniedRealmIds && [] === $hidingBlocksRealmIds ? null : [$deniedRealmIds, $hidingBlocksRealmIds];
    }

    /**
     * @param array{0: array<int|string|null>, 1: array<int|string|null>} $realmIds see getDeniedRealmIds()
     */
    private function applyDeniedRealms(QueryBuilder $qb, string $nodeIdExpression, array $realmIds): void
    {
        [$deniedRealmIds, $hidingBlocksRealmIds] = $realmIds;
        if ([] !== $deniedRealmIds) {
            $qb->andWhere($qb->expr()->notIn(
                $nodeIdExpression,
                sprintf('SELECT IDENTITY(rn.node) FROM %s rn WHERE rn.realm IN (:deniedRealmIds)', RealmNode::class)
            ))->setParameter('deniedRealmIds', $deniedRealmIds);
        }
        if ([] !== $hidingBlocksRealmIds) {
            $qb->andWhere($qb->expr()->notIn(
                $nodeIdExpression,
                sprintf(
                    'SELECT IDENTITY(hbrn.node) FROM %s hbrn INNER JOIN hbrn.node hbn INNER JOIN hbn.nodeType hbnt '
                    . 'WHERE hbrn.realm IN (:hidingBlocksRealmIds) AND hbnt.reachable = false',
                    RealmNode::class
                )
            ))->setParameter('hidingBlocksRealmIds', $hidingBlocksRealmIds);
        }
    }

    /**
     * @param QueryBuilder $qb
     * @param string $property
     * @param mixed $value
     *
     * @return Event
     */
    protected function dispatchQueryBuilderBuildEvent(QueryBuilder $qb, string $property, mixed $value): object
    {
        // @phpstan-ignore-next-line
        return $this->dispatcher->dispatch(
            new QueryBuilderNodesSourcesBuildEvent($qb, $property, $value, $this->getEntityName())
        );
    }

    /**
     * @param QueryBuilder $qb
     * @param string $property
     * @param mixed $value
     *
     * @return Event
     */
    protected function dispatchQueryBuilderApplyEvent(QueryBuilder $qb, string $property, mixed $value): object
    {
        // @phpstan-ignore-next-line
        return $this->dispatcher->dispatch(
            new QueryBuilderNodesSourcesApplyEvent($qb, $property, $value, $this->getEntityName())
        );
    }

    /**
     * @param Query  $query
     *
     * @return Event
     */
    protected function dispatchQueryEvent(Query $query): object
    {
        // @phpstan-ignore-next-line
        return $this->dispatcher->dispatch(
            new QueryNodesSourcesEvent($query, $this->getEntityName())
        );
    }

    /**
     * Add a tag filtering to queryBuilder.
     *
     * @param array        $criteria
     * @param QueryBuilder $qb
     */
    protected function filterByTag(array &$criteria, QueryBuilder $qb): void
    {
        if (key_exists('tags', $criteria)) {
            if (!$this->hasJoinedNode($qb, static::NODESSOURCES_ALIAS)) {
                $qb->innerJoin(
                    static::NODESSOURCES_ALIAS . '.node',
                    static::NODE_ALIAS
                );
            }

            $this->buildTagFiltering($criteria, $qb);
        }
    }

    /**
     * Reimplementing findBy features… with extra things.
     *
     * * key => array('<=', $value)
     * * key => array('<', $value)
     * * key => array('>=', $value)
     * * key => array('>', $value)
     * * key => array('BETWEEN', $value, $value)
     * * key => array('LIKE', $value)
     * * key => array('NOT IN', $array)
     * * key => 'NOT NULL'
     *
     * You even can filter with node fields, examples:
     *
     * * `node.published => true`
     * * `node.nodeName => 'page1'`
     *
     * @param array        $criteria
     * @param QueryBuilder $qb
     */
    protected function filterByCriteria(
        array &$criteria,
        QueryBuilder $qb
    ): void {
        $simpleQB = new SimpleQueryBuilder($qb);
        /*
         * Reimplementing findBy features…
         */
        foreach ($criteria as $key => $value) {
            if ($key == "tags" || $key == "tagExclusive") {
                continue;
            }
            /**
             * Main QueryBuilder dispatch loop for
             * custom properties criteria.
             * @var QueryBuilderNodesSourcesBuildEvent $event
             */
            $event = $this->dispatchQueryBuilderBuildEvent($qb, $key, $value);

            if (!$event->isPropagationStopped()) {
                /*
                 * compute prefix for
                 * filtering node relation fields
                 */
                $prefix = static::NODESSOURCES_ALIAS . '.';
                // Dots are forbidden in field definitions
                $baseKey = $simpleQB->getParameterKey($key);
                $qb->andWhere($simpleQB->buildExpressionWithoutBinding($value, $prefix, $key, $baseKey));
            }
        }
    }

    /**
     * Bind parameters to generated query.
     *
     * @param array $criteria
     * @param QueryBuilder $qb
     */
    protected function applyFilterByCriteria(array &$criteria, QueryBuilder $qb): void
    {
        /*
         * Reimplementing findBy features…
         */
        $simpleQB = new SimpleQueryBuilder($qb);
        foreach ($criteria as $key => $value) {
            if ($key == "tags" || $key == "tagExclusive") {
                continue;
            }

            /** @var QueryBuilderNodesSourcesApplyEvent $event */
            $event = $this->dispatchQueryBuilderApplyEvent($qb, $key, $value);
            if (!$event->isPropagationStopped()) {
                $simpleQB->bindValue($key, $value);
            }
        }
    }


    /**
     * @param QueryBuilder $qb
     * @param string $prefix
     * @return QueryBuilder
     */
    public function alterQueryBuilderWithAuthorizationChecker(
        QueryBuilder $qb,
        string $prefix = EntityRepository::NODESSOURCES_ALIAS
    ): QueryBuilder {
        if (true === $this->isDisplayingAllNodesStatuses()) {
            if (!$this->hasJoinedNode($qb, $prefix)) {
                $qb->innerJoin($prefix . '.node', static::NODE_ALIAS);
            }
            return $qb;
        }

        if (true === $this->isDisplayingNotPublishedNodes() || $this->previewResolver->isPreview()) {
            /*
             * Forbid deleted node for backend user when authorizationChecker not null.
             */
            if (!$this->hasJoinedNode($qb, $prefix)) {
                $qb->innerJoin($prefix . '.node', static::NODE_ALIAS);
            }
            $qb->andWhere($qb->expr()->lte(static::NODE_ALIAS . '.status', Node::PUBLISHED));
            if (true !== $this->isDisplayingNotPublishedNodes()) {
                $this->previewChrootResolver?->restrictQueryBuilder($qb, static::NODE_ALIAS, $prefix . '.publishedAt');
            }
        } else {
            /*
             * Forbid unpublished node for anonymous and not backend users.
             */
            if (!$this->hasJoinedNode($qb, $prefix)) {
                $qb->innerJoin($prefix . '.node', static::NODE_ALIAS);
            }
            $qb->andWhere($qb->expr()->eq(static::NODE_ALIAS . '.status', Node::PUBLISHED));
        }
        return $qb;
    }

    /**
     * Create a secure query with node.published = true if user is
     * not a Backend user.
     *
     * @param array $criteria
     * @param array|null $orderBy
     * @param int|null $limit
     * @param int|null $offset
     * @return QueryBuilder
     */
    protected function getContextualQuery(
        array &$criteria,
        array $orderBy = null,
        $limit = null,
        $offset = null
    ): QueryBuilder {
        return $this->buildContextualQuery($criteria, $orderBy, $limit, $offset, true);
    }

    /**
     * getContextualQuery() body, with or without the realm filter: findOneByIgnoringRealms() only skips it.
     *
     * @param int|null $limit
     * @param int|null $offset
     */
    private function buildContextualQuery(
        array &$criteria,
        ?array $orderBy,
        $limit,
        $offset,
        bool $realmFiltered
    ): QueryBuilder {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $this->alterQueryBuilderWithAuthorizationChecker($qb, static::NODESSOURCES_ALIAS);
        if ($realmFiltered) {
            $this->filterByDeniedRealms($qb);
        }
        $qb->addSelect(static::NODE_ALIAS);
        /*
         * Filtering by tag
         */
        $this->filterByTag($criteria, $qb);
        $this->filterByCriteria($criteria, $qb);

        // Add ordering
        if (null !== $orderBy) {
            foreach ($orderBy as $key => $value) {
                if (\str_contains($key, 'node.')) {
                    $simpleKey = str_replace('node.', '', $key);
                    $qb->addOrderBy(static::NODE_ALIAS . '.' . $simpleKey, $value);
                } else {
                    $qb->addOrderBy(static::NODESSOURCES_ALIAS . '.' . $key, $value);
                }
            }
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }
        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        return $qb;
    }

    /**
     * Create a secured count query with node.published = true if user is
     * not a Backend user and if authorizationChecker is defined.
     *
     * This method allows to pre-filter Nodes with a given translation.
     *
     * @param array $criteria
     * @return QueryBuilder
     */
    protected function getCountContextualQuery(array &$criteria)
    {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $this->alterQueryBuilderWithAuthorizationChecker($qb, static::NODESSOURCES_ALIAS);
        $this->filterByDeniedRealms($qb);
        /*
         * Filtering by tag
         */
        $this->filterByTag($criteria, $qb);
        $this->filterByCriteria($criteria, $qb);

        return $qb->select($qb->expr()->countDistinct(static::NODESSOURCES_ALIAS . '.id'));
    }

    /**
     * Just like the countBy method but with relational criteria.
     *
     * @param array $criteria
     *
     * @return int
     * @throws \Doctrine\ORM\NoResultException
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function countBy(mixed $criteria): int
    {
        $query = $this->getCountContextualQuery($criteria);
        $this->dispatchQueryBuilderEvent($query, $this->getEntityName());
        $this->applyFilterByTag($criteria, $query);
        $this->applyFilterByCriteria($criteria, $query);

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /**
     * A secure findBy with which user must be a backend user
     * to see unpublished nodes.
     *
     * Reimplementing findBy features with extra things.
     *
     * * key => array('<=', $value)
     * * key => array('<', $value)
     * * key => array('>=', $value)
     * * key => array('>', $value)
     * * key => array('BETWEEN', $value, $value)
     * * key => array('LIKE', $value)
     * * key => array('NOT IN', $array)
     * * key => 'NOT NULL'
     *
     * You even can filter with node fields, examples:
     *
     * * `node.published => true`
     * * `node.nodeName => 'page1'`
     *
     * Or filter by tags:
     *
     * * `tags => $tag1`
     * * `tags => [$tag1, $tag2]`
     * * `tags => [$tag1, $tag2], tagExclusive => true`
     *
     * @param array $criteria
     * @param array|null $orderBy
     * @param int|null $limit
     * @param int|null $offset
     * @return array<NodesSources>|Paginator<NodesSources>
     */
    public function findBy(
        array $criteria,
        array $orderBy = null,
        $limit = null,
        $offset = null
    ) {
        $qb = $this->getContextualQuery(
            $criteria,
            $orderBy,
            $limit,
            $offset
        );
        /*
         * Eagerly fetch UrlAliases
         * to limit SQL query count
         */
        $qb->leftJoin(static::NODESSOURCES_ALIAS . '.urlAliases', 'ua')
            ->addSelect('ua')
        ;
        $qb->setCacheable(true);
        $this->dispatchQueryBuilderEvent($qb, $this->getEntityName());
        $this->applyFilterByTag($criteria, $qb);
        $this->applyFilterByCriteria($criteria, $qb);
        $query = $qb->getQuery();
        $this->dispatchQueryEvent($query);

        if (
            null !== $limit &&
            null !== $offset
        ) {
            /*
             * We need to use Doctrine paginator
             * if a limit is set because of the default inner join
             */
            return new Paginator($query);
        } else {
            return $query->getResult();
        }
    }

    /**
     * A secure findOneBy with which user must be a backend user
     * to see unpublished nodes.
     *
     * @param array $criteria
     * @param array|null $orderBy
     *
     * @return null|NodesSources
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function findOneBy(
        array $criteria,
        array $orderBy = null
    ): ?NodesSources {
        return $this->findOneByCriteria($criteria, $orderBy, true);
    }

    /**
     * findOneBy() without the realm filter, for path resolution only: a node-source gated by a realm
     * must still resolve, so that its caller answers 401 (realm challenge) instead of 404.
     *
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function findOneByIgnoringRealms(array $criteria): ?NodesSources
    {
        return $this->findOneByCriteria($criteria, null, false);
    }

    /**
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    private function findOneByCriteria(array $criteria, ?array $orderBy, bool $realmFiltered): ?NodesSources
    {
        $qb = $realmFiltered
            ? $this->getContextualQuery($criteria, $orderBy, 1, null)
            : $this->buildContextualQuery($criteria, $orderBy, 1, null, false);
        /*
         * Eagerly fetch UrlAliases
         * to limit SQL query count
         */
        $qb->leftJoin(static::NODESSOURCES_ALIAS . '.urlAliases', 'ua')
            ->addSelect('ua')
        ;
        $qb->setCacheable(true);
        $this->dispatchQueryBuilderEvent($qb, $this->getEntityName());
        $this->applyFilterByTag($criteria, $qb);
        $this->applyFilterByCriteria($criteria, $qb);
        $query = $qb->getQuery();
        $this->dispatchQueryEvent($query);

        return $query->getOneOrNullResult();
    }

    /**
     * Search nodes sources by using Solr search engine.
     *
     * @param string $query Solr query string (for example: `text:Lorem Ipsum`)
     * @param int $limit Result number to fetch (default: all)
     * @param bool $ignoreRealms Back-office searches are not filtered by realms
     * @return array<SolrSearchResultItem<NodesSources>>
     */
    public function findBySearchQuery(string $query, int $limit = 25, bool $ignoreRealms = false): array
    {
        if (null !== $this->nodeSourceSearchHandler) {
            try {
                $this->nodeSourceSearchHandler->boostByUpdateDate();
                $arguments = $ignoreRealms ? ['ignoreRealms' => true] : [];
                if ($this->isDisplayingNotPublishedNodes()) {
                    $arguments['status'] = ['<=', Node::PUBLISHED];
                }
                if ($this->isDisplayingAllNodesStatuses()) {
                    $arguments['status'] = ['<=', Node::DELETED];
                }

                if ($limit > 0) {
                    return $this->nodeSourceSearchHandler->search($query, $arguments, $limit)->getResultItems();
                }
                return $this->nodeSourceSearchHandler->search($query, $arguments, 999999)->getResultItems();
            } catch (SolrServerNotAvailableException $exception) {
                return [];
            }
        }
        return [];
    }

    /**
     * Search nodes sources by using Solr search engine
     * and a specific translation.
     *
     * @param string $query Solr query string (for example: `text:Lorem Ipsum`)
     * @param TranslationInterface $translation Current translation
     * @param int $limit
     * @return SearchResultsInterface
     */
    public function findBySearchQueryAndTranslation($query, TranslationInterface $translation, $limit = 25)
    {
        if (null !== $this->nodeSourceSearchHandler) {
            try {
                $params = [
                    'translation' => $translation,
                ];

                if ($limit > 0) {
                    return $this->nodeSourceSearchHandler->search($query, $params, $limit);
                } else {
                    return $this->nodeSourceSearchHandler->search($query, $params, 999999);
                }
            } catch (SolrServerNotAvailableException $exception) {
                return new SolrSearchResults([], $this->_em);
            }
        }
        return new SolrSearchResults([], $this->_em);
    }

    /**
     * Search Nodes-Sources using LIKE condition on title
     * meta-title, meta-keywords, meta-description.
     *
     * @param string $textQuery
     * @param int $limit
     * @param array $nodeTypes
     * @param bool $onlyVisible
     * @param array $additionalCriteria
     * @return array
     */
    public function findByTextQuery(
        string $textQuery,
        int $limit = 0,
        array $nodeTypes = [],
        bool $onlyVisible = false,
        array $additionalCriteria = []
    ) {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $qb->addSelect(static::NODE_ALIAS)
            ->addSelect('ua')
            ->leftJoin(static::NODESSOURCES_ALIAS . '.urlAliases', 'ua')
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like(static::NODESSOURCES_ALIAS . '.title', ':query'),
                $qb->expr()->like(static::NODESSOURCES_ALIAS . '.metaTitle', ':query'),
                $qb->expr()->like(static::NODESSOURCES_ALIAS . '.metaDescription', ':query')
            ))
            ->orderBy(static::NODESSOURCES_ALIAS . '.title', 'ASC')
            ->setParameter(':query', '%' . $textQuery . '%');

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        /*
         * Alteration always join node table.
         */
        $this->alterQueryBuilderWithAuthorizationChecker($qb, static::NODESSOURCES_ALIAS);

        if (count($nodeTypes) > 0) {
            $additionalCriteria['node.nodeType'] = $nodeTypes;
        }

        if (true === $onlyVisible) {
            $additionalCriteria['node.visible'] = true;
        }

        $this->dispatchQueryBuilderEvent($qb, $this->getEntityName());

        if (count($additionalCriteria) > 0) {
            $this->prepareComparisons($additionalCriteria, $qb, static::NODESSOURCES_ALIAS);
            $this->applyFilterByCriteria($additionalCriteria, $qb);
        }

        $query = $qb->getQuery();
        $this->dispatchQueryEvent($query);

        return $query->getResult();
    }

    /**
     * Find latest updated NodesSources using Log table.
     *
     * @param int $maxResult
     * @return Paginator
     */
    public function findByLatestUpdated(int $maxResult = 5): Paginator
    {
        $subQuery = $this->_em->createQueryBuilder();
        $subQuery->select('slog.entityId')
            ->from(Log::class, 'slog')
            ->andWhere($subQuery->expr()->eq('slog.entityClass', ':entityClass'))
            ->orderBy('slog.datetime', 'DESC');

        $query = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $query
            ->andWhere($query->expr()->in(static::NODESSOURCES_ALIAS . '.id', $subQuery->getQuery()->getDQL()))
            ->setParameter(':entityClass', NodesSources::class)
            ->setMaxResults($maxResult)
        ;

        return new Paginator($query->getQuery());
    }

    /**
     * Get node-source parent according to its translation.
     *
     * @param NodesSources $nodeSource
     *
     * @return NodesSources|null
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function findParent(NodesSources $nodeSource)
    {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $qb->select(static::NODESSOURCES_ALIAS . ', n, ua')
            ->innerJoin(static::NODESSOURCES_ALIAS . '.node', static::NODE_ALIAS)
            ->innerJoin('n.children', 'cn')
            ->leftJoin(static::NODESSOURCES_ALIAS . '.urlAliases', 'ua')
            ->andWhere($qb->expr()->eq('cn.id', ':childNodeId'))
            ->andWhere($qb->expr()->eq(static::NODESSOURCES_ALIAS . '.translation', ':translation'))
            ->setParameter('childNodeId', $nodeSource->getNode()->getId())
            ->setParameter('translation', $nodeSource->getTranslation())
            ->setMaxResults(1)
            ->setCacheable(true);

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * @param Node $node
     * @param TranslationInterface|null $translation
     * @return mixed|null
     */
    public function findOneByNodeAndTranslation(Node $node, ?TranslationInterface $translation)
    {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);

        $qb->select(static::NODESSOURCES_ALIAS)
            ->andWhere($qb->expr()->eq(static::NODESSOURCES_ALIAS . '.node', ':node'))
            ->setMaxResults(1)
            ->setParameter('node', $node)
            ->setCacheable(true);

        if (null !== $translation) {
            $qb->andWhere($qb->expr()->eq(static::NODESSOURCES_ALIAS . '.translation', ':translation'))
                ->setParameter('translation', $translation);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * @inheritdoc
     *
     * Extends EntityRepository to make join possible with «node.» prefix.
     * Required if making search with EntityListManager and filtering by node criteria.
     */
    protected function prepareComparisons(array &$criteria, QueryBuilder $qb, $alias)
    {
        $simpleQB = new SimpleQueryBuilder($qb);

        foreach ($criteria as $key => $value) {
            /*
             * Main QueryBuilder dispatch loop for
             * custom properties criteria.
             */
            $event = $this->dispatchQueryBuilderBuildEvent($qb, $key, $value);

            if (!$event->isPropagationStopped()) {
                $baseKey = $simpleQB->getParameterKey($key);
                if (\str_contains($key, 'node.nodeType.')) {
                    if (!$this->hasJoinedNode($qb, $alias)) {
                        $qb->innerJoin($alias . '.node', static::NODE_ALIAS);
                    }
                    if (!$this->hasJoinedNodeType($qb, $alias)) {
                        $qb->innerJoin(static::NODE_ALIAS . '.nodeType', static::NODETYPE_ALIAS);
                    }
                    $prefix = static::NODETYPE_ALIAS . '.';
                    $simpleKey = str_replace('node.nodeType.', '', $key);
                    $qb->andWhere($simpleQB->buildExpressionWithoutBinding($value, $prefix, $simpleKey, $baseKey));
                } elseif (\str_contains($key, 'node.')) {
                    if (!$this->hasJoinedNode($qb, $alias)) {
                        $qb->innerJoin($alias . '.node', static::NODE_ALIAS);
                    }
                    $prefix = static::NODE_ALIAS . '.';
                    $simpleKey = str_replace('node.', '', $key);
                    $qb->andWhere($simpleQB->buildExpressionWithoutBinding($value, $prefix, $simpleKey, $baseKey));
                } else {
                    $qb->andWhere($simpleQB->buildExpressionWithoutBinding($value, $alias . '.', $key, $baseKey));
                }
            }
        }

        return $qb;
    }

    /**
     * @inheritDoc
     */
    protected function createSearchBy(
        string $pattern,
        QueryBuilder $qb,
        array &$criteria = [],
        string $alias = EntityRepository::DEFAULT_ALIAS
    ): QueryBuilder {
        $qb = parent::createSearchBy($pattern, $qb, $criteria, $alias);
        $this->alterQueryBuilderWithAuthorizationChecker($qb, $alias);

        return $qb;
    }

    /**
     * @inheritDoc
     */
    public function searchBy(
        string $pattern,
        array $criteria = [],
        array $orders = [],
        $limit = null,
        $offset = null,
        string $alias = EntityRepository::DEFAULT_ALIAS
    ): array|Paginator {
        return parent::searchBy($pattern, $criteria, $orders, $limit, $offset, static::NODESSOURCES_ALIAS);
    }

    /**
     * @param NodesSources  $nodesSources
     * @param NodeTypeFieldInterface $field
     * @deprecated Use findByNodesSourcesAndFieldNameAndTranslation instead
     * @return array|null
     */
    public function findByNodesSourcesAndFieldAndTranslation(
        NodesSources $nodesSources,
        NodeTypeFieldInterface $field
    ): ?array {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $qb->select('ns, n, ua')
            ->innerJoin('ns.node', static::NODE_ALIAS)
            ->leftJoin('ns.urlAliases', 'ua')
            ->innerJoin('n.aNodes', 'ntn')
            ->andWhere($qb->expr()->eq('ntn.fieldName', ':fieldName'))
            ->andWhere($qb->expr()->eq('ntn.nodeA', ':nodeA'))
            ->andWhere($qb->expr()->eq('ns.translation', ':translation'))
            ->addOrderBy('ntn.position', 'ASC')
            ->setCacheable(true);

        $this->alterQueryBuilderWithAuthorizationChecker($qb);
        $this->filterByDeniedRealms($qb);

        $qb->setParameter('fieldName', $field->getName())
            ->setParameter('nodeA', $nodesSources->getNode())
            ->setParameter('translation', $nodesSources->getTranslation());

        return $qb->getQuery()->getResult();
    }

    /**
     * @param NodesSources  $nodesSources
     * @param string $fieldName
     *
     * @return array|null
     */
    public function findByNodesSourcesAndFieldNameAndTranslation(
        NodesSources $nodesSources,
        string $fieldName
    ): ?array {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $qb->select('ns, n, ua')
            ->innerJoin('ns.node', static::NODE_ALIAS)
            ->leftJoin('ns.urlAliases', 'ua')
            ->innerJoin('n.aNodes', 'ntn')
            ->andWhere($qb->expr()->eq('ntn.fieldName', ':fieldName'))
            ->andWhere($qb->expr()->eq('ntn.nodeA', ':nodeA'))
            ->andWhere($qb->expr()->eq('ns.translation', ':translation'))
            ->addOrderBy('ntn.position', 'ASC')
            ->setCacheable(true);

        $this->alterQueryBuilderWithAuthorizationChecker($qb);
        $this->filterByDeniedRealms($qb);

        $qb->setParameter('fieldName', $fieldName)
            ->setParameter('nodeA', $nodesSources->getNode())
            ->setParameter('translation', $nodesSources->getTranslation());

        return $qb->getQuery()->getResult();
    }

    public function findByNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(static::NODESSOURCES_ALIAS);
        $qb->select('ns, n, ua')
            ->innerJoin('ns.node', static::NODE_ALIAS)
            ->innerJoin('ns.translation', static::TRANSLATION_ALIAS)
            ->leftJoin('ns.urlAliases', 'ua')
            ->andWhere($qb->expr()->eq('n.id', ':node'))
            ->addOrderBy(static::TRANSLATION_ALIAS . '.defaultTranslation', 'DESC')
            ->addOrderBy(static::TRANSLATION_ALIAS . '.locale', 'ASC')
            ->setParameter('node', $node)
            ->setCacheable(true);

        $this->alterQueryBuilderWithAuthorizationChecker($qb);
        if (!$this->previewResolver->isPreview()) {
            $qb->andWhere($qb->expr()->eq(static::TRANSLATION_ALIAS . '.available', ':available'))
                ->setParameter('available', true);
        }

        return $qb->getQuery()->getResult();
    }

    protected function classicLikeComparison(
        string $pattern,
        QueryBuilder $qb,
        string $alias = EntityRepository::DEFAULT_ALIAS
    ): QueryBuilder {
        $qb = parent::classicLikeComparison($pattern, $qb, $alias);
        $qb
            ->innerJoin($alias . '.node', static::NODE_ALIAS)
            ->leftJoin(static::NODE_ALIAS . '.attributeValues', 'av')
            ->leftJoin('av.attributeValueTranslations', 'avt')
        ;
        $value =  '%' . strip_tags(\mb_strtolower($pattern)) . '%';
        $qb->orWhere($qb->expr()->like('LOWER(avt.value)', $qb->expr()->literal($value)));
        $qb->orWhere($qb->expr()->like('LOWER(' . static::NODE_ALIAS . '.nodeName)', $qb->expr()->literal($value)));
        return $qb;
    }

    /**
     * Get every nodeSources parents from direct parent to farthest ancestor.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria
     * @return array<NodesSources>
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function findParents(
        NodesSources $nodeSource,
        ?array $criteria = null
    ): array {
        $parentsNodeSources = [];

        if (null === $criteria) {
            $criteria = [];
        }

        $parent = $nodeSource;

        while (null !== $parent) {
            $criteria = array_merge(
                $criteria,
                [
                    'node' => $parent->getNode()->getParent(),
                    'translation' => $nodeSource->getTranslation(),
                ]
            );
            $currentParent = $this->findOneBy(
                $criteria,
                []
            );

            if (null !== $currentParent) {
                $parentsNodeSources[] = $currentParent;
            }

            $parent = $currentParent;
        }

        return $parentsNodeSources;
    }

    /**
     * Get children nodes sources to lock with current translation.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria Additional criteria
     * @param array|null $order Non default ordering
     *
     * @return Paginator<NodesSources>|array<NodesSources>
     */
    public function findChildren(
        NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): Paginator|array {
        $defaultCriteria = [
            'node.parent' => $nodeSource->getNode(),
            'translation' => $nodeSource->getTranslation(),
        ];

        if (null !== $order) {
            $defaultOrder = $order;
        } else {
            $defaultOrder = [
                'node.position' => 'ASC',
            ];
        }

        if (null !== $criteria) {
            $defaultCriteria = array_merge($defaultCriteria, $criteria);
        }

        return $this->findBy(
            $defaultCriteria,
            $defaultOrder
        );
    }

    /**
     * Get first node-source among current node-source children.
     *
     * @param NodesSources|null $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findFirstChild(
        ?NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        $defaultCriteria = [
            'node.parent' => $nodeSource?->getNode() ?? null,
        ];

        if (null !== $nodeSource) {
            $defaultCriteria['translation'] = $nodeSource->getTranslation();
        }

        if (null !== $order) {
            $defaultOrder = $order;
        } else {
            $defaultOrder = [
                'node.position' => 'ASC',
            ];
        }

        if (null !== $criteria) {
            $defaultCriteria = array_merge($defaultCriteria, $criteria);
        }

        return $this->findOneBy(
            $defaultCriteria,
            $defaultOrder
        );
    }

    /**
     * Get last node-source among current node-source children.
     *
     * @param NodesSources|null $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findLastChild(
        ?NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        $defaultCriteria = [
            'node.parent' => $nodeSource?->getNode() ?? null,
        ];

        if (null !== $nodeSource) {
            $defaultCriteria['translation'] = $nodeSource->getTranslation();
        }

        if (null !== $order) {
            $defaultOrder = $order;
        } else {
            $defaultOrder = [
                'node.position' => 'DESC',
            ];
        }

        if (null !== $criteria) {
            $defaultCriteria = array_merge($defaultCriteria, $criteria);
        }

        return $this->findOneBy(
            $defaultCriteria,
            $defaultOrder
        );
    }

    /**
     * Get first node-source in the same parent as current node-source.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findFirstSibling(
        NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        if (null !== $nodeSource->getParent()) {
            return $this->findFirstChild($nodeSource->getParent(), $criteria, $order);
        }
        return $this->findFirstChild(null, $criteria, $order);
    }

    /**
     * Get last node-source in the same parent as current node-source.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findLastSibling(
        NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        if (null !== $nodeSource->getParent()) {
            return $this->findLastChild($nodeSource->getParent(), $criteria, $order);
        }
        return $this->findLastChild(null, $criteria, $order);
    }

    /**
     * Get previous node-source from hierarchy.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findPrevious(
        NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        if ($nodeSource->getNode()->getPosition() <= 1) {
            return null;
        }

        $defaultCriteria = [
            /*
             * Use < operator to get first next nodeSource
             * even if it’s not the next position index
             */
            'node.position' => [
                '<',
                $nodeSource
                    ->getNode()
                    ->getPosition(),
            ],
            'node.parent' => $nodeSource->getNode()->getParent(),
            'translation' => $nodeSource->getTranslation(),
        ];
        if (null !== $criteria) {
            $defaultCriteria = array_merge($defaultCriteria, $criteria);
        }

        if (null === $order) {
            $order = [];
        }

        $order['node.position'] = 'DESC';

        return $this->findOneBy(
            $defaultCriteria,
            $order
        );
    }

    /**
     * Get next node-source from hierarchy.
     *
     * @param NodesSources $nodeSource
     * @param array|null $criteria
     * @param array|null $order
     *
     * @return NodesSources|null
     * @throws NonUniqueResultException
     */
    public function findNext(
        NodesSources $nodeSource,
        array $criteria = null,
        array $order = null
    ): ?NodesSources {
        $defaultCriteria = [
            /*
             * Use > operator to get first next nodeSource
             * even if it’s not the next position index
             */
            'node.position' => [
                '>',
                $nodeSource
                    ->getNode()
                    ->getPosition(),
            ],
            'node.parent' => $nodeSource->getNode()->getParent(),
            'translation' => $nodeSource->getTranslation(),
        ];
        if (null !== $criteria) {
            $defaultCriteria = array_merge($defaultCriteria, $criteria);
        }

        if (null === $order) {
            $order = [];
        }

        $order['node.position'] = 'ASC';

        return $this->findOneBy(
            $defaultCriteria,
            $order
        );
    }
}
