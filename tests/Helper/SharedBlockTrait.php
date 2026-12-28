<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Builds nodes and shared block placements (AliasBlock, `block` field), deleted by deleteNodes(). To use along with
 * DoctrineTrait.
 */
trait SharedBlockTrait
{
    /** @var list<int> */
    private array $nodeIds = [];

    private function node(string $nodeTypeName, ?Node $parent = null, NodeStatus $status = NodeStatus::PUBLISHED, ?string $title = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        self::assertInstanceOf(NodeType::class, $nodeType);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        $parent = $this->managed($parent);
        $source = $container->get(UniqueNodeGenerator::class)->generate($nodeType, $translation, $parent, flush: false);
        $source->setTitle($title ?? 'shared '.$nodeTypeName.' '.uniqid());
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setStatus($status);
        $this->em()->flush();
        $this->nodeIds[] = (int) $source->getNode()->getId();

        return $source;
    }

    private function place(Node $block, Node $parent, NodeStatus $status = NodeStatus::PUBLISHED): NodesSources
    {
        $placement = $this->node('AliasBlock', $parent, $status);
        $this->refer($placement->getNode(), $block, 'block');

        return $placement;
    }

    private function refer(Node $from, Node $to, string $field): void
    {
        $this->em()->persist((new NodesToNodes($this->managed($from) ?? $from, $this->managed($to) ?? $to))->setFieldName($field)->setPosition(1));
        $this->em()->flush();
    }

    /**
     * The node of the current entity manager, which may have been cleared.
     */
    private function managed(?Node $node): ?Node
    {
        return null !== $node ? $this->em()->find(Node::class, $node->getId()) : null;
    }

    private function deleteNodes(): void
    {
        // Children first: their parent is not deleted in cascade.
        foreach (array_reverse($this->nodeIds) as $id) {
            $this->connection()->executeStatement('DELETE FROM nodes WHERE id = :id', ['id' => $id]);
        }
        $this->nodeIds = [];
    }
}
