<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Routing;

use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;

/**
 * Loads the NodePathTree of some nodes with one query per tree level.
 */
final readonly class NodePathTreeLoader
{
    public function __construct(
        private AllStatusesNodeRepository $nodeRepository,
    ) {
    }

    /**
     * @param list<int> $nodeIds       nodes loaded with their ancestors
     * @param int|null  $descendantsOf one of these nodes, loaded with its descendants (deleted ones excluded)
     */
    public function load(array $nodeIds, ?int $descendantsOf = null): NodePathTree
    {
        $nodes = [];
        for ($ids = array_values(array_unique($nodeIds)); [] !== $ids; $ids = self::missingParents($level, $nodes)) {
            $level = $this->nodeRepository->findPathNodes($ids);
            $nodes += $level;
        }
        // ponytail: the whole branch is held in memory (scalars only), stream it if branches reach 100 000 nodes.
        // Nodes already expanded are skipped: a cycle of parents in the database would never end.
        $expanded = [];
        for ($ids = null !== $descendantsOf ? [$descendantsOf] : []; [] !== $ids; $ids = array_keys(array_diff_key($level, $expanded))) {
            $expanded += array_flip($ids);
            $level = $this->nodeRepository->findPathNodes($ids, true);
            $nodes += $level;
        }

        return new NodePathTree($nodes);
    }

    /**
     * @param array<int, array{parent: int|null}> $level
     * @param array<int, mixed>                   $nodes
     *
     * @return list<int>
     */
    private static function missingParents(array $level, array $nodes): array
    {
        $parents = array_filter(array_column($level, 'parent'), fn (?int $id) => null !== $id && !isset($nodes[$id]));

        return array_values(array_unique($parents));
    }
}
