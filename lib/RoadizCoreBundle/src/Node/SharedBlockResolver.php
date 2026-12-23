<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesToNodesRepository;

/**
 * Shared blocks, as declared by the `sharedBlock` key of node-types (NodeType::getSharedBlock()): a shared block is
 * an ordinary node, shown in several pages by its placements, the nodes of a declaring node-type which reference it
 * in the declared field.
 *
 * It answers for the whole site, without any access check: callers filter what they disclose.
 */
final readonly class SharedBlockResolver
{
    /** Placements followed by findPagesShowing() by default. */
    public const int MAX_PLACEMENTS = 500;

    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private NodesToNodesRepository $nodesToNodesRepository,
        private AllStatusesNodeRepository $nodeRepository,
        private AllStatusesNodesSourcesRepository $nodesSourcesRepository,
    ) {
    }

    /**
     * @return array<string, string> name of the field referencing the shared block, by placement node-type name;
     *                               empty when no node-type declares shared blocks
     */
    public function getPlacementFields(): array
    {
        $fields = [];
        foreach ($this->nodeTypes->all() as $nodeType) {
            if (null !== $sharedBlock = $nodeType->getSharedBlock()) {
                $fields[$nodeType->getName()] = $sharedBlock['field'];
            }
        }

        return $fields;
    }

    /**
     * @return list<string> names of the node-types holding the new shared blocks, empty when none is declared
     */
    public function getContainerTypes(): array
    {
        $containers = [];
        foreach ($this->nodeTypes->all() as $nodeType) {
            $containers[] = $nodeType->getSharedBlock()['container'] ?? null;
        }

        return array_values(array_unique(array_filter($containers)));
    }

    /**
     * Published pages showing the node, in the translation: its own page (itself or its closest reachable
     * ancestor), and the pages of the published placements of any node between them, followed through nested shared
     * blocks. Two queries per tree level, whatever the number of placements.
     *
     * @return list<NodesSources>|null distinct pages, none when no node-type declares shared blocks; null when more
     *                                 than $maxPlacements placements show the node
     */
    public function findPagesShowing(int $nodeId, TranslationInterface $translation, int $maxPlacements = self::MAX_PLACEMENTS): ?array
    {
        $fields = $this->getPlacementFields();
        if ([] === $fields) {
            return [];
        }

        $pages = [];
        $placements = [];
        $visited = [];
        $level = [$nodeId];
        while ([] !== $level) {
            $visited += array_flip($level);
            $next = $this->nodesToNodesRepository->findPublishedReferrerIds($level, $fields, $maxPlacements + 1);
            $placements += array_flip($next);
            if (\count($placements) > $maxPlacements) {
                return null;
            }
            foreach ($this->nodeRepository->findParentsAndNodeTypes($level) as $id => $node) {
                if (true === $this->nodeTypes->get($node['nodeTypeName'])?->isReachable()) {
                    $pages[] = $id;
                } elseif (null !== $node['parentId']) {
                    $next[] = $node['parentId'];
                }
            }
            $level = array_values(array_filter(array_unique($next), fn (int $id) => !isset($visited[$id])));
        }

        return $this->nodesSourcesRepository->findPublishedByNodeIdsAndTranslation($pages, $translation);
    }
}
