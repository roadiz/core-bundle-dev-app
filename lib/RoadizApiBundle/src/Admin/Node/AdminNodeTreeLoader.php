<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Loads node trees level by level (tree and export endpoints): one count and one children query
 * per level, children restricted to the actor's scope (chroot and its descendants) in the query,
 * deleted nodes excluded, sorted by position then id, with their node-sources. A tree of more
 * than `roadiz_api.admin.tree_max_nodes` nodes is a 422, refused before its nodes are loaded.
 *
 * @internal
 */
final readonly class AdminNodeTreeLoader
{
    public function __construct(
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
        #[Autowire(param: 'roadiz_api.admin.tree_max_nodes')]
        private int $maxNodes,
    ) {
    }

    /**
     * @param list<Node>      $roots
     * @param array<int>|null $scope          ids of the actor's chroot and its descendants, null without chroot
     * @param int|null        $perPage        children loaded per node, null for all of them
     * @param bool            $hiddenChildren whether children hidden from the back-office tree (node
     *                                        `hideChildren`, node-type `hidingNodes`) are loaded, else counted only
     * @param string          $tooLarge       how to get a smaller tree, appended to the 422 message
     *
     * @return array{array<int, list<Node>>, array<int, int>} children by parent id, for the nodes whose
     *                                                        children are loaded, and children count by node
     *                                                        id, nodes without children omitted
     */
    public function load(array $roots, int $depth, ?array $scope, ?int $perPage, bool $hiddenChildren, string $tooLarge): array
    {
        $total = \count($roots);
        $counts = [];
        /** @var array<int, list<Node>> $children */
        $children = [];
        $level = $roots;
        for ($levelDepth = 0; [] !== $level; ++$levelDepth) {
            $levelCounts = $this->nodeRepository->countChildren(self::ids($level), $scope);
            $counts += $levelCounts;
            if ($levelDepth === $depth) {
                break;
            }

            $loaded = self::ids($hiddenChildren ? $level : array_filter($level, fn (Node $node) => !$this->hidesChildren($node)));
            $total += array_sum(array_map(fn (int $count) => min($count, $perPage ?? $count), array_intersect_key($levelCounts, array_flip($loaded))));
            if ($total > $this->maxNodes) {
                throw new UnprocessableEntityHttpException(\sprintf('The tree has more than %d nodes: %s', $this->maxNodes, $tooLarge));
            }
            $children += array_fill_keys($loaded, []);
            // Without a per-node cap, the bound checked above caps the children of each node.
            $level = $this->nodeRepository->findChildren(array_values(array_filter($loaded, fn (int $id) => isset($levelCounts[$id]))), $scope, $perPage ?? $this->maxNodes);
            foreach ($level as $child) {
                $children[(int) $child->getParent()?->getId()][] = $child;
            }
        }

        return [$children, $counts];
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
     * @param array<Node> $nodes
     *
     * @return list<int>
     */
    public static function ids(array $nodes): array
    {
        return array_values(array_map(fn (Node $node) => (int) $node->getId(), $nodes));
    }
}
