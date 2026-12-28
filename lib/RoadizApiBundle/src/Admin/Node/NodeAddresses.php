<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Routing\NodePathTree;
use RZ\Roadiz\CoreBundle\Routing\NodePathTreeLoader;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Addresses (absolute paths) of node-sources whatever their status, as the public website generates them. One query per
 * tree level above the nodes, whatever their number.
 *
 * @internal
 */
final readonly class NodeAddresses
{
    public function __construct(
        private NodePathTreeLoader $treeLoader,
        private UrlGeneratorInterface $urlGenerator,
        private DecoratedNodeTypes $nodeTypes,
    ) {
    }

    /**
     * @param array<Node> $nodes
     *
     * @return array<int, array<string, string|null>> address by locale (sorted) by node id, null when not reachable
     */
    public function forNodes(array $nodes): array
    {
        $tree = $this->treeLoader->load(AdminNodeTreeLoader::ids($nodes));
        $addresses = [];
        foreach ($nodes as $node) {
            $id = (int) $node->getId();
            $addresses[$id] = [];
            foreach ($node->getNodeSources() as $source) {
                $addresses[$id][$source->getTranslation()->getLocale()] = $this->isReachable($id, $tree) ? $this->path($source, $tree) : null;
            }
            ksort($addresses[$id]);
        }

        return $addresses;
    }

    /**
     * Same rule as ReachablePages.
     */
    public function isReachable(int $nodeId, NodePathTree $tree): bool
    {
        $node = $tree->nodes[$nodeId] ?? null;

        return null !== $node && !$node['shadow'] && true === $this->nodeTypes->get($node['nodeType'])?->isReachable();
    }

    /**
     * The path of a node-source in this tree, reachable or not.
     */
    public function path(NodesSources $source, NodePathTree $tree): string
    {
        return $this->urlGenerator->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
            NodePathTree::PARAMETER => $tree,
        ]);
    }
}
