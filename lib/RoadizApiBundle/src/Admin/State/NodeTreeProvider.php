<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeField;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTreeNode;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/tree` (root nodes, NodeVoter::READ_AT_ROOT), `GET /api/admin/nodes/{id}/tree`
 * (null, so 404, unless NodeVoter::READ is granted) and `GET /api/admin/nodes/{id}/children` (a
 * page of the children of a node, 404 unless NodeVoter::READ is granted on it): nodes with their
 * children down to `depth` (default 1, 0 for the children pages), at most `childrenPerPage`
 * (default 50) per node, sorted by position then id. `childrenNext` links the next children page
 * of a node whose children are partially loaded or not loaded. Children and children counts are
 * restricted to the actor's scope (chroot and its descendants) in the query, deleted nodes
 * excluded. Children hidden from the back-office tree (node `hideChildren`, node-type
 * `hidingNodes`) are counted, not loaded. A tree of more than `roadiz_api.admin.tree_max_nodes`
 * nodes is a 422, refused before its nodes are loaded.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminTreeNode>
 */
final readonly class NodeTreeProvider implements AdminFilteredCollectionProviderInterface
{
    public const int CHILDREN_PER_PAGE = 50;
    public const int MAX_CHILDREN_PER_PAGE = 100;
    private const string CHILDREN_ROUTE = 'admin_node_children_get_collection';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
        private AdminNodeNormalizer $normalizer,
        private AdminPagination $pagination,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(param: 'roadiz_api.admin.tree_max_nodes')]
        private int $maxNodes,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminTreeNode>|AdminTreeNode|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminTreeNode|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $collection = $operation instanceof CollectionOperationInterface;
        $filters = $context['filters'] ?? [];
        // Children pages default to the children themselves: their own children are linked by `childrenNext`.
        $depth = self::integer($filters, 'depth', $collection && isset($uriVariables['id']) ? 0 : 1, 0, 999999);
        $perPage = self::integer($filters, 'childrenPerPage', self::CHILDREN_PER_PAGE, 1, self::MAX_CHILDREN_PER_PAGE);
        $chroot = $this->chrootResolver->getChroot($user);
        $scope = null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null;

        $parent = null;
        if (isset($uriVariables['id'])) {
            $id = $uriVariables['id'];
            $parent = \is_int($id) || (\is_string($id) && ctype_digit($id)) ? $this->nodeRepository->find((int) $id) : null;
            if (null === $parent || !$this->authorizationChecker->isGranted(NodeVoter::READ, $parent)) {
                if ($collection) {
                    throw new NotFoundHttpException('Not Found');
                }

                return null;
            }
            if (!$collection) {
                return $this->build([$parent], $depth, $perPage, $scope)[0];
            }
        }

        $roots = $this->pagination->paginateQuery(
            $this->nodeRepository->createAdminListQueryBuilder(
                $scope,
                false,
                null !== $parent ? ['parent' => (int) $parent->getId()] : ['root' => true],
                ['position' => 'ASC'],
            ),
            fn (Node $node) => $node,
            $operation,
            $context,
        );

        return new TraversablePaginator(
            new \ArrayIterator($this->build(iterator_to_array($roots, false), $depth, $perPage, $scope)),
            $roots->getCurrentPage(),
            $roots->getItemsPerPage(),
            $roots->getTotalItems(),
        );
    }

    /**
     * Loads the trees level by level: one count and one children query per level, at most
     * `$perPage` children per node.
     *
     * @param list<Node>      $roots
     * @param array<int>|null $scope
     *
     * @return list<AdminTreeNode>
     */
    private function build(array $roots, int $depth, int $perPage, ?array $scope): array
    {
        $total = \count($roots);
        $counts = [];
        /** @var array<int, list<Node>> $children children by parent id, for the nodes whose children are loaded */
        $children = [];
        $level = $roots;
        for ($levelDepth = 0; [] !== $level; ++$levelDepth) {
            $levelCounts = $this->nodeRepository->countChildren(self::ids($level), $scope);
            $counts += $levelCounts;
            if ($levelDepth === $depth) {
                break;
            }

            $loaded = self::ids(array_filter($level, fn (Node $node) => !$this->hidesChildren($node)));
            $total += array_sum(array_map(fn (int $count) => min($count, $perPage), array_intersect_key($levelCounts, array_flip($loaded))));
            if ($total > $this->maxNodes) {
                throw new UnprocessableEntityHttpException(\sprintf('The tree has more than %d nodes: lower "depth" or "childrenPerPage", or list children with /api/admin/nodes/{id}/children.', $this->maxNodes));
            }
            $children += array_fill_keys($loaded, []);
            $level = $this->nodeRepository->findChildren(array_values(array_filter($loaded, fn (int $id) => isset($levelCounts[$id]))), $scope, $perPage);
            foreach ($level as $child) {
                $children[(int) $child->getParent()?->getId()][] = $child;
            }
        }

        $nodes = array_merge($roots, ...array_values($children));
        $stackTypes = $this->nodeRepository->findStackTypeNames(self::ids($nodes));
        $proposed = [];
        foreach ($nodes as $node) {
            $proposed[$node->getNodeTypeName()] ??= $this->proposedChildTypes($node->getNodeTypeName());
        }

        return array_map(fn (Node $root) => $this->toResource($root, $children, $counts, $stackTypes, $proposed, $perPage), $roots);
    }

    /**
     * @param array<int, list<Node>>      $children
     * @param array<int, int>             $counts
     * @param array<int, list<string>>    $stackTypes
     * @param array<string, list<string>> $proposed   proposed child types by node-type name
     */
    private function toResource(Node $node, array $children, array $counts, array $stackTypes, array $proposed, int $perPage): AdminTreeNode
    {
        $id = (int) $node->getId();
        $count = $counts[$id] ?? 0;
        // Next children page: page 1 when no child is loaded, page 2 after the first loaded page.
        $nextPage = match (true) {
            0 === $count => null,
            !isset($children[$id]) => 1,
            \count($children[$id]) < $count => 2,
            default => null,
        };

        return new AdminTreeNode(
            $node,
            $id,
            $node->getNodeName(),
            $node->getNodeTypeName(),
            $node->getStatus()->getLabel(),
            $node->isVisible(),
            $node->getPosition(),
            $this->normalizer->sources($node, false),
            $count,
            array_values(array_unique([...$proposed[$node->getNodeTypeName()] ?? [], ...$stackTypes[$id] ?? []])),
            isset($children[$id])
                ? array_map(fn (Node $child) => $this->toResource($child, $children, $counts, $stackTypes, $proposed, $perPage), $children[$id])
                : null,
            null !== $nextPage
                ? $this->urlGenerator->generate(self::CHILDREN_ROUTE, ['id' => $id, 'page' => $nextPage, 'itemsPerPage' => $perPage])
                : null,
        );
    }

    /**
     * Whether the back-office tree hides the children of the node (they are listed apart).
     */
    private function hidesChildren(Node $node): bool
    {
        $nodeType = $this->nodeTypes->get($node->getNodeTypeName());

        return $node->isHidingChildren() || ($nodeType instanceof NodeType && $nodeType->isHidingNodes());
    }

    /**
     * Defaults of the `children-nodes` fields the user may view.
     *
     * @return list<string>
     */
    private function proposedChildTypes(string $nodeTypeName): array
    {
        $nodeType = $this->nodeTypes->get($nodeTypeName);
        $types = [];
        foreach ($nodeType instanceof NodeType ? $nodeType->getFields() : [] as $field) {
            if (
                $field instanceof NodeTypeField
                && FieldType::CHILDREN_T === $field->getType()
                && $this->authorizationChecker->isGranted(NodeTypeFieldVoter::VIEW, $field)
            ) {
                $types = [...$types, ...AdminNodeTypeField::fromField($field)->proposedNodeTypes ?? []];
            }
        }

        return $types;
    }

    /**
     * @param array<mixed> $filters
     */
    private static function integer(array $filters, string $name, int $default, int $min, int $max): int
    {
        $value = $filters[$name] ?? null;
        if (null === $value) {
            return $default;
        }
        if (!\is_string($value) || 1 !== preg_match('/^(0|[1-9]\d{0,5})$/', $value) || (int) $value < $min || (int) $value > $max) {
            throw new BadRequestHttpException(\sprintf('"%s" must be an integer between %d and %d.', $name, $min, $max));
        }

        return (int) $value;
    }

    /**
     * @param array<Node> $nodes
     *
     * @return list<int>
     */
    private static function ids(array $nodes): array
    {
        return array_values(array_map(fn (Node $node) => (int) $node->getId(), $nodes));
    }
}
