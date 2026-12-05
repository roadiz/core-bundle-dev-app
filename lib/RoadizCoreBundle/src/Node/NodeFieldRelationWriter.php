<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\EntityHandler\NodeHandler;
use RZ\Roadiz\CoreBundle\EntityHandler\NodesSourcesHandler;

/**
 * Replaces the documents, nodes or custom-forms referenced by a node-type field.
 *
 * Positions start at 0 and follow the given order. Changes are persisted but not flushed.
 * Each call uses its own handler, so the service holds no state between calls.
 */
final readonly class NodeFieldRelationWriter
{
    public function __construct(private HandlerFactoryInterface $handlerFactory)
    {
    }

    /**
     * @param list<array{document: Document, hotspot: ?array, imageCropAlignment: ?string}> $documents
     */
    public function replaceDocuments(NodesSources $nodeSource, NodeTypeField $field, array $documents): void
    {
        /** @var NodesSourcesHandler $handler */
        $handler = $this->handlerFactory->getHandler($nodeSource);
        $handler->cleanDocumentsFromField($field, false);

        $position = 0.0;
        foreach ($documents as $item) {
            $handler->addDocumentForField(
                $item['document'],
                $field,
                false,
                $position,
                $item['hotspot'],
                $item['imageCropAlignment'],
            );
            ++$position;
        }
    }

    /**
     * @param list<Node> $nodes
     */
    public function replaceNodes(Node $node, NodeTypeField $field, array $nodes): void
    {
        /** @var NodeHandler $handler */
        $handler = $this->handlerFactory->getHandler($node);
        $handler->cleanNodesFromField($field, false);

        $position = 0.0;
        foreach ($nodes as $referencedNode) {
            $handler->addNodeForField($referencedNode, $field, false, $position);
            ++$position;
        }
    }

    /**
     * @param list<CustomForm> $customForms
     */
    public function replaceCustomForms(Node $node, NodeTypeField $field, array $customForms): void
    {
        /** @var NodeHandler $handler */
        $handler = $this->handlerFactory->getHandler($node);
        $handler->cleanCustomFormsFromField($field, false);

        $position = 0.0;
        foreach ($customForms as $customForm) {
            $handler->addCustomFormForField($customForm, $field, false, $position);
            ++$position;
        }
    }
}
