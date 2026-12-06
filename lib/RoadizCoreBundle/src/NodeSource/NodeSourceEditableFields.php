<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;

/**
 * Node-type fields edited on a node-source: the visible ones, universal fields included only where they are
 * edited (see needsUniversalFields()). Field access votes are left to the caller.
 */
final readonly class NodeSourceEditableFields
{
    public function __construct(private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository)
    {
    }

    /**
     * Universal fields are edited on the default translation, or on any translation of a node without a
     * default translation node-source; they are then copied to the other translations.
     */
    public function needsUniversalFields(NodesSources $source): bool
    {
        return $source->getTranslation()->isDefaultTranslation()
            || !$this->allStatusesNodesSourcesRepository->hasDefaultTranslationSource($source->getNode());
    }

    /**
     * @return list<NodeTypeField>
     */
    public function fields(NodesSources $source, NodeType $nodeType): array
    {
        $withUniversal = $this->needsUniversalFields($source);

        return array_values(array_filter(
            $nodeType->getFields()->toArray(),
            fn (NodeTypeField $field) => $field->isVisible() && ($withUniversal || !$field->isUniversal()),
        ));
    }
}
