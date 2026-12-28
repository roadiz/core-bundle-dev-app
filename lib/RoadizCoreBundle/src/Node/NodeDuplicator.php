<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * Handles node duplication.
 *
 * Use it as a service and pass the node to duplicate()
 * instead of constructing it with a node.
 */
final readonly class NodeDuplicator
{
    public function __construct(
        private ?Node $originalNode,
        private ObjectManager $objectManager,
        private NodeNamePolicyInterface $nodeNamePolicy,
    ) {
    }

    /**
     * Warning this method flush entityManager at its end.
     *
     * @param Node|null $node node to duplicate, defaults to the node given to the constructor
     */
    public function duplicate(?Node $node = null): Node
    {
        $originalNode = $node ?? $this->originalNode ?? throw new \LogicException('No node to duplicate.');
        $this->objectManager->refresh($originalNode);

        if ($originalNode->isLocked()) {
            throw new \RuntimeException('Locked node cannot be duplicated.');
        }

        $parent = $originalNode->getParent();
        $node = clone $originalNode;
        $clones = $this->mapClonesByOriginalId($originalNode, $node);

        if ($this->objectManager->contains($node)) {
            $this->objectManager->clear();
        }

        if (null !== $parent) {
            /** @var Node $parent */
            $parent = $this->objectManager->find(Node::class, $parent->getId());
            $node->setParent($parent);
        }
        // Demote cloned node to draft
        $node->setStatus(NodeStatus::DRAFT);

        $node = $this->doDuplicate($node);
        $this->doDuplicateRealmNodes($clones);
        $this->objectManager->flush();
        $this->objectManager->refresh($node);

        return $node;
    }

    /**
     * Node::__clone() clones children in the same order as the original ones.
     *
     * @return array<int|string, Node> cloned nodes indexed by original node id
     */
    private function mapClonesByOriginalId(Node $original, Node $clone): array
    {
        $clones = [$original->getId() => $clone];
        $clonedChildren = $clone->getChildren()->getValues();
        foreach ($original->getChildren()->getValues() as $i => $child) {
            $clones += $this->mapClonesByOriginalId($child, $clonedChildren[$i]);
        }

        return $clones;
    }

    /**
     * Duplicated nodes keep the realms of their original nodes, so that a copy
     * is never less protected than its source.
     *
     * Warning, do not do any FLUSH here to preserve transactional integrity.
     *
     * @param array<int|string, Node> $clones cloned nodes indexed by original node id
     */
    private function doDuplicateRealmNodes(array $clones): void
    {
        /** @var RealmNode[] $realmNodes */
        $realmNodes = $this->objectManager->getRepository(RealmNode::class)->findBy([
            'node' => array_keys($clones),
        ]);
        foreach ($realmNodes as $realmNode) {
            $copy = new RealmNode();
            $copy->setNode($clones[$realmNode->getNode()->getId()]);
            $copy->setRealm($realmNode->getRealm());
            $copy->setInheritanceType($realmNode->getInheritanceType());
            $this->objectManager->persist($copy);
        }
    }

    /**
     * Warning, do not do any FLUSH here to preserve transactional integrity.
     */
    private function doDuplicate(Node &$node): Node
    {
        $nodeSource = $node->getNodeSources()->first();
        if (false === $nodeSource) {
            throw new \RuntimeException('Node source is missing.');
        }
        $node->setNodeName(
            $this->nodeNamePolicy->getSafeNodeName($nodeSource)
        );

        /** @var Node $child */
        foreach ($node->getChildren() as $child) {
            $child->setParent($node);
            $this->doDuplicate($child);
        }

        /** @var NodesSources $nodeSource */
        foreach ($node->getNodeSources() as $nodeSource) {
            $this->objectManager->persist($nodeSource);

            /** @var NodesSourcesDocuments $nsDoc */
            foreach ($nodeSource->getDocumentsByFields() as $nsDoc) {
                $nsDoc->setNodeSource($nodeSource);
                $doc = $nsDoc->getDocument();
                $nsDoc->setDocument($doc);
                $nsDoc->setFieldName($nsDoc->getFieldName());
                $this->objectManager->persist($nsDoc);
            }
        }

        /*
         * Duplicate Node to Node relationship
         */
        $this->doDuplicateNodeRelations($node);
        /*
         * Duplicate Node attributes values
         */
        /** @var AttributeValue $attributeValue */
        foreach ($node->getAttributeValues() as $attributeValue) {
            $this->objectManager->persist($attributeValue);
            foreach ($attributeValue->getAttributeValueTranslations() as $attributeValueTranslation) {
                $this->objectManager->persist($attributeValueTranslation);
            }
        }

        /*
         * Persist duplicated node
         */
        $this->objectManager->persist($node);

        return $node;
    }

    /**
     * Duplicate Node to Node relationship.
     *
     * Warning, do not do any FLUSH here to preserve transactional integrity.
     */
    private function doDuplicateNodeRelations(Node $node): void
    {
        /** @var NodesToNodes[] $nodeRelations */
        $nodeRelations = $node->getBNodes()->toArray();
        foreach ($nodeRelations as $position => $nodeRelation) {
            $ntn = new NodesToNodes($node, $nodeRelation->getNodeB());
            $ntn->setFieldName($nodeRelation->getFieldName());
            $ntn->setPosition($position);
            $this->objectManager->persist($ntn);
        }
    }
}
