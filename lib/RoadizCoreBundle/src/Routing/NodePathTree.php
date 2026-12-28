<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Routing;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * What the paths of some nodes are made of, loaded in bulk with their ancestors by NodePathTreeLoader. Given to
 * NodeRouter::generate() as the PARAMETER parameter, node-source paths are read from it instead of the database and
 * the URL cache: many paths without a query for each one, or, with(), the paths a change would give.
 *
 * Listeners of NodesSourcesPathGeneratingEvent still apply, and still read the current state of the node-source.
 *
 * @phpstan-type PathNode array{
 *     parent: int|null,
 *     nodeName: string,
 *     nodeType: string,
 *     visible: bool,
 *     home: bool,
 *     shadow: bool,
 *     aliases: array<int, list<string>>
 * }
 */
final readonly class NodePathTree
{
    public const string PARAMETER = '_node_path_tree';

    /**
     * @param array<int, PathNode> $nodes by node id; `aliases` holds the URL aliases (by id) of each node-source, by
     *                                    translation id
     */
    public function __construct(
        public array $nodes,
    ) {
    }

    /**
     * The tree of generation parameters, null without any or when it does not hold the node.
     *
     * @param array<string, mixed> $parameters
     */
    public static function fromParameters(array $parameters, NodesSources $source): ?self
    {
        $tree = $parameters[self::PARAMETER] ?? null;

        return $tree instanceof self && isset($tree->nodes[(int) $source->getNode()->getId()]) ? $tree : null;
    }

    public static function translationId(NodesSources $source): int
    {
        $id = $source->getTranslation()->getId();

        return is_numeric($id) ? (int) $id : throw new \LogicException('Node-source translation has no numeric ID.');
    }

    /**
     * The same tree with some properties of a node changed (`aliases`: only of the given translations).
     *
     * @param array{parent?: int|null, nodeName?: string, visible?: bool, home?: bool, shadow?: bool, aliases?: array<int, list<string>>} $changes
     */
    public function with(int $nodeId, array $changes): self
    {
        $node = $this->nodes[$nodeId] ?? throw new \LogicException('This node is not in the tree.');
        if (isset($changes['aliases'])) {
            $changes['aliases'] = array_replace($node['aliases'], $changes['aliases']);
        }

        return new self(array_replace($this->nodes, [$nodeId => [...$node, ...$changes]]));
    }

    public function isHome(int $nodeId): bool
    {
        return $this->nodes[$nodeId]['home'];
    }

    /**
     * Same rule as NodesSources::getIdentifier().
     */
    public function identifier(int $nodeId, int $translationId): string
    {
        $alias = $this->nodes[$nodeId]['aliases'][$translationId][0] ?? '';

        return '' !== $alias ? $alias : $this->nodes[$nodeId]['nodeName'];
    }

    /**
     * Same rule as OptimizedNodesSourcesGraphPathAggregator: the visible ancestors translated in this translation, home
     * excluded, then the node.
     */
    public function path(int $nodeId, int $translationId): string
    {
        $tokens = [$this->identifier($nodeId, $translationId)];
        $id = $this->nodes[$nodeId]['parent'];
        $seen = [$nodeId => true];
        while (null !== $id && !isset($seen[$id]) && null !== $node = $this->nodes[$id] ?? null) {
            $seen[$id] = true;
            $aliases = $node['aliases'][$translationId] ?? null;
            if (null !== $aliases && $node['visible'] && !$node['home']) {
                array_push($tokens, ...([] !== $aliases ? $aliases : [$node['nodeName']]));
            }
            $id = $node['parent'];
        }

        return implode('/', array_reverse($tokens));
    }

    /**
     * The node then its loaded descendants, level by level.
     *
     * @return list<int>
     */
    public function subtree(int $nodeId): array
    {
        $children = [];
        foreach ($this->nodes as $id => $node) {
            // Not below itself: a cycle of parents would never end.
            if ($id !== $nodeId) {
                $children[$node['parent'] ?? 0][] = $id;
            }
        }
        $ids = [$nodeId];
        for ($i = 0; isset($ids[$i]); ++$i) {
            array_push($ids, ...($children[$ids[$i]] ?? []));
        }

        return $ids;
    }
}
