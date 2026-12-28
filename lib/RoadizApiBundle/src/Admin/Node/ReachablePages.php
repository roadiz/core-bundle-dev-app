<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;

/**
 * Page of a node: the node itself when reachable (reachable node-type, not a shadow node), else
 * its closest reachable ancestor, e.g. the page holding a block.
 *
 * @internal
 */
final readonly class ReachablePages
{
    public function __construct(
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
    ) {
    }

    /**
     * One query per tree level above the deepest unreachable node.
     *
     * @param list<int>      $nodeIds
     * @param list<int>|null $scope   ids of the readable nodes, null for every node: a page outside is null
     *
     * @return array<int, int|null> page id by node id, null without a readable reachable page
     */
    public function forNodes(array $nodeIds, ?array $scope): array
    {
        $readable = null !== $scope ? array_flip($scope) : null;
        $known = [];
        $fetched = [];
        $pages = [];
        $todo = array_values(array_unique($nodeIds));
        while ([] !== $todo) {
            $known += $this->nodeRepository->findParentsAndNodeTypes($todo);
            $fetched += array_flip($todo);
            $todo = [];
            foreach ($nodeIds as $id) {
                if (\array_key_exists($id, $pages)) {
                    continue;
                }
                $current = $id;
                $seen = [];
                while (null !== $current && isset($known[$current]) && !$this->isReachable($known[$current])) {
                    $seen[$current] = true;
                    $parent = $known[$current]['parent'];
                    // A cycle of parents has no page.
                    $current = null !== $parent && isset($seen[$parent]) ? null : $parent;
                }
                if (null !== $current && !isset($known[$current]) && !isset($fetched[$current])) {
                    $todo[] = $current;
                    continue;
                }
                $pages[$id] = null !== $current && isset($known[$current]) && (null === $readable || isset($readable[$current])) ? $current : null;
            }
            $todo = array_values(array_unique($todo));
        }

        return $pages;
    }

    /**
     * @param array{parent: int|null, nodeType: string, shadow: bool} $node
     */
    private function isReachable(array $node): bool
    {
        $nodeType = $this->nodeTypes->get($node['nodeType']);

        return !$node['shadow'] && $nodeType instanceof NodeType && $nodeType->isReachable();
    }
}
