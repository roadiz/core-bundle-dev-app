<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Node\ProposedChildTypes;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * `unproposed_blocks` report: readable blocks (nodes of a node-type that is not reachable, deleted
 * excluded) whose node-type is not proposed for the children of their parent (ProposedChildTypes:
 * defaults of its `children-nodes` fields, then its stack types). A block whose parent proposes no
 * node-type is not reported: nothing tells where it belongs. Reachable nodes (pages under pages)
 * are not blocks. A parent outside the actor's chroot (or `under`) is not revealed.
 *
 * @internal
 */
final readonly class UnproposedBlocksReport implements AdminReportInterface
{
    public function __construct(
        private NodeReportScope $scope,
        private ProposedChildTypes $proposedChildTypes,
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'unproposed_blocks';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Blocks of a non-proposed node-type';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Readable blocks (nodes of a node-type that is not reachable, deleted excluded) whose node-type is not proposed '
            .'by their parent (defaults of its children-nodes fields, then its stack types), sorted by id: `node`, `nodeType`, '
            .'`title`, `status`, `parent` (`id`, `nodeType`, `status`) and `proposedNodeTypes`. A parent proposing no '
            .'node-type is not checked.';
    }

    #[\Override]
    public function getParameters(): array
    {
        return NodeReportScope::PARAMETERS;
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->scope->isGranted($actor);
    }

    #[\Override]
    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        [$nodeIds, $nodeTypes] = $this->scope->resolve($actor, $filters);
        $blocks = [];
        $proposed = [];
        foreach ($this->nodeTypes->all() as $nodeType) {
            if (!$nodeType->isReachable() && (null === $nodeTypes || \in_array($nodeType->getName(), $nodeTypes, true))) {
                $blocks[] = $nodeType->getName();
            }
            if ([] !== $defaults = $this->proposedChildTypes->fieldDefaults($nodeType->getName())) {
                $proposed[$nodeType->getName()] = $defaults;
            }
        }

        [$rows, $total] = $this->nodeRepository->findUnproposedChildren($nodeIds, $blocks, $proposed, $offset, $limit);
        $parentTypes = [];
        foreach ($rows as $row) {
            $parentTypes[$row['parent']] = (string) $row['parentNodeType'];
        }
        $parentProposed = $this->proposedChildTypes->forNodes($parentTypes);

        return [array_map(fn (array $row) => [
            'node' => $row['node'],
            'nodeType' => $row['nodeType'],
            'title' => $row['title'],
            'status' => $row['status'],
            'parent' => ['id' => $row['parent'], 'nodeType' => $row['parentNodeType'], 'status' => $row['parentStatus']],
            'proposedNodeTypes' => $parentProposed[$row['parent']] ?? [],
        ], $rows), $total];
    }
}
