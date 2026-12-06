<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Ajax;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\Filter\NodePublishedOrIdFilter;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandlerInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\SearchResultItemInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AjaxNodesExplorerController extends AbstractAjaxExplorerController
{
    public function __construct(
        private readonly ?NodeSourceSearchHandlerInterface $nodeSourceSearchHandler,
        private readonly NodeTypes $nodeTypesBag,
        private readonly AllStatusesNodeRepository $allStatusesNodeRepository,
        private readonly NodeChrootResolver $nodeChrootResolver,
        private readonly NodeOffspringResolverInterface $nodeOffspringResolver,
        ExplorerItemFactoryInterface $explorerItemFactory,
        EventDispatcherInterface $eventDispatcher,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        SerializerInterface $serializer,
        TranslatorInterface $translator,
    ) {
        parent::__construct(
            $explorerItemFactory,
            $eventDispatcher,
            $entityListManagerFactory,
            $managerRegistry,
            $serializer,
            $translator
        );
    }

    protected function getItemPerPage(): int
    {
        return 30;
    }

    protected function isSearchEngineAvailable(Request $request): bool
    {
        // Node ancestors are not indexed: a chrooted user search cannot be restricted to its chroot.
        return null !== $this->nodeSourceSearchHandler
            && '' !== $request->get('search')
            && null === $this->getChrootOffspringIds();
    }

    /**
     * Ids of the current user chroot and its descendants (chroot node included, as NodeVoter::READ does),
     * null when the user has no chroot.
     *
     * @return array<int>|null
     */
    private function getChrootOffspringIds(): ?array
    {
        $chroot = $this->nodeChrootResolver->getChroot($this->getUser());

        return null !== $chroot ? $this->nodeOffspringResolver->getAllOffspringIds($chroot) : null;
    }

    #[Route(
        path: '/rz-admin/ajax/nodes/explore',
        name: 'nodesAjaxExplorerPage',
        methods: ['GET'],
        format: 'json'
    )]
    public function indexAction(Request $request): JsonResponse
    {
        // Only requires Search permission for nodes
        $this->denyAccessUnlessGranted(NodeVoter::SEARCH);

        $criteria = $this->parseFilterFromRequest($request);
        $sorting = $this->parseSortingFromRequest($request);
        if ($this->isSearchEngineAvailable($request)) {
            $responseArray = $this->getSolrSearchResults($request, $criteria);
        } else {
            $responseArray = $this->getNodeSearchResults($request, $criteria, $sorting);
        }

        if ($request->query->has('tagId') && $request->get('tagId') > 0) {
            $responseArray['filters'] = array_merge($responseArray['filters'], [
                'tagId' => $request->get('tagId'),
            ]);
        }

        return $this->createSerializedResponse($responseArray);
    }

    protected function parseFilterFromRequest(Request $request): array
    {
        $arrayFilter = [
            'status' => ['<=', NodeStatus::ARCHIVED],
        ];

        // Chrooted users can pick nodes inside their chroot, and published nodes anywhere.
        $chrootOffspringIds = $this->getChrootOffspringIds();
        if (null !== $chrootOffspringIds) {
            $arrayFilter[NodePublishedOrIdFilter::PARAMETER] = $chrootOffspringIds;
        }

        if ($request->query->has('tagId') && $request->get('tagId') > 0) {
            $tag = $this->managerRegistry->getRepository(Tag::class)->find($request->get('tagId'));

            $arrayFilter['tags'] = [$tag];
        }

        if ($request->query->has('nodeTypes')) {
            $nodeTypesRequest = $request->get('nodeTypes');
            if (\is_string($nodeTypesRequest) && '' !== trim($nodeTypesRequest)) {
                $nodeTypesRequest = array_filter(explode(',', $nodeTypesRequest));
            }
            if (\is_array($nodeTypesRequest) && count($nodeTypesRequest) > 0) {
                /** @var NodeType[] $nodeTypes */
                $nodeTypes = array_filter(array_map(fn (string $nodeTypeName) => $this->nodeTypesBag->get(trim($nodeTypeName)), $nodeTypesRequest));

                if (count($nodeTypes) > 0) {
                    $arrayFilter['nodeTypeName'] = array_map(fn (NodeType $nodeType) => $nodeType->getName(), $nodeTypes);
                }
            }
        }

        return $arrayFilter;
    }

    protected function parseSortingFromRequest(Request $request): array
    {
        if ($request->query->has('sort-alpha')) {
            return [
                'nodeName' => 'ASC',
            ];
        }

        return [
            'updatedAt' => 'DESC',
        ];
    }

    protected function getNodeSearchResults(Request $request, array $criteria, array $sorting = []): array
    {
        /*
         * Manage get request to filter list
         */
        $listManager = $this->createEntityListManager(
            Node::class,
            $criteria,
            $sorting
        );
        $listManager->setDisplayingNotPublishedNodes(true);
        $listManager->setItemPerPage($this->getItemPerPage());
        $listManager->handle();

        $nodes = $listManager->getEntities();
        $nodesArray = $this->normalizeNodes($nodes);

        return [
            'status' => 'confirm',
            'statusCode' => 200,
            'nodes' => $nodesArray,
            'nodesCount' => $listManager->getItemCount(),
            'filters' => $listManager->getAssignation(),
        ];
    }

    protected function getSolrSearchResults(
        Request $request,
        array $arrayFilter,
    ): array {
        if (null === $this->nodeSourceSearchHandler) {
            throw new ServiceUnavailableHttpException('Search engine is not available.');
        }

        $this->nodeSourceSearchHandler->boostByUpdateDate();
        $currentPage = $request->get('page', 1);
        $searchQuery = $request->get('search');

        if (!\is_string($searchQuery)) {
            throw new InvalidParameterException('Search query must be a string');
        }
        if (empty($searchQuery)) {
            throw new InvalidParameterException('Search query cannot be empty');
        }
        if ($currentPage < 1) {
            throw new InvalidParameterException('Current page must be greater than 0');
        }

        $results = $this->nodeSourceSearchHandler->search(
            $searchQuery,
            $arrayFilter,
            $this->getItemPerPage(),
            true,
            (int) $currentPage
        );
        $pageCount = ceil($results->getResultCount() / $this->getItemPerPage());
        $nodesArray = $this->normalizeNodes($results);

        return [
            'status' => 'confirm',
            'statusCode' => 200,
            'nodes' => $nodesArray,
            'nodesCount' => $results->getResultCount(),
            'filters' => [
                'currentPage' => $currentPage,
                'itemCount' => $results->getResultCount(),
                'itemPerPage' => $this->getItemPerPage(),
                'pageCount' => $pageCount,
                'nextPage' => $currentPage < $pageCount ? $currentPage + 1 : null,
            ],
        ];
    }

    /**
     * Get a Node list from an array of id.
     */
    #[Route(
        path: '/rz-admin/ajax/nodes/list',
        name: 'nodesAjaxByArray',
        methods: ['GET'],
        format: 'json'
    )]
    public function listAction(Request $request): JsonResponse
    {
        // Only requires Search permission for nodes
        $this->denyAccessUnlessGranted(NodeVoter::SEARCH);

        $cleanNodeIds = array_filter($request->query->filter('ids', [], \FILTER_DEFAULT, [
            'flags' => \FILTER_FORCE_ARRAY,
        ]));
        $nodesArray = [];

        if (count($cleanNodeIds) > 0) {
            // Nodes in the trash are listed too: saving a form must not drop the values that reference them.
            $nodes = $this->allStatusesNodeRepository
                ->findBy([
                    'id' => $cleanNodeIds,
                ]);

            // Sort array by ids given in request
            $nodes = $this->sortIsh($nodes, $cleanNodeIds);
            $nodesArray = $this->normalizeNodes($nodes);

            $deletedIds = array_map(fn (Node $node) => $node->getId(), array_filter($nodes, fn (Node $node) => $node->isDeleted()));
            $nodesArray = array_map(fn (array $item) => \in_array($item['id'], $deletedIds, true) ? [
                ...$item,
                'displayable' => sprintf('%s (%s)', $item['displayable'], $this->translator->trans('node.deleted')),
            ] : $item, $nodesArray);

            /*
             * Unpublished nodes outside the user chroot (deleted ones included) are kept as anonymous references (id only),
             * so that saving a node does not drop references the user cannot see.
             */
            $chrootOffspringIds = $this->getChrootOffspringIds();
            if (null !== $chrootOffspringIds) {
                $visibleIds = [
                    ...$chrootOffspringIds,
                    ...array_map(fn (Node $node) => $node->getId(), array_filter($nodes, fn (Node $node) => $node->isPublished())),
                ];
                $nodesArray = array_map(fn (array $item) => \in_array($item['id'], $visibleIds, true) ? $item : [
                    'id' => $item['id'],
                    'classname' => '',
                    'displayable' => $this->translator->trans('node.outside_of_chroot'),
                    'editItem' => null,
                    'thumbnail' => null,
                    'published' => false,
                    'color' => null,
                ], $nodesArray);
            }
        }

        return $this->createSerializedResponse([
            'status' => 'confirm',
            'statusCode' => 200,
            'items' => $nodesArray,
        ]);
    }

    /**
     * Normalize response Node list result.
     *
     * @param iterable<Node|NodesSources|SearchResultItemInterface> $nodes
     *
     * @return array<array<string, mixed>>
     */
    private function normalizeNodes(iterable $nodes): array
    {
        $nodesArray = [];

        foreach ($nodes as $node) {
            if ($node instanceof SearchResultItemInterface) {
                $item = $node->getItem();
                if ($item instanceof NodesSources || $item instanceof Node) {
                    $this->normalizeItem($item, $nodesArray);
                }
            } else {
                $this->normalizeItem($node, $nodesArray);
            }
        }

        return array_values($nodesArray);
    }

    private function normalizeItem(NodesSources|Node $item, array &$nodesArray): void
    {
        $model = $this->explorerItemFactory->createForEntity($item);
        if (!key_exists((string) $model->getId(), $nodesArray)) {
            $nodesArray[(string) $model->getId()] = $model->toArray();
        }
    }
}
