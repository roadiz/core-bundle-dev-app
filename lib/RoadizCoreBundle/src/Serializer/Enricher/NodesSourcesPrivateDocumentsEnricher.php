<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Serializer\Enricher;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\Documents\Models\BaseDocumentInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Removes private documents from NodesSources documents fields: like /api/documents,
 * API output never exposes private documents.
 */
final readonly class NodesSourcesPrivateDocumentsEnricher implements NormalizationEnricherInterface
{
    /**
     * @param \Closure(): NodeTypes $nodeTypes closure: NodeTypes loads node-types with the Serializer
     */
    public function __construct(
        #[AutowireServiceClosure(NodeTypes::class)]
        private \Closure $nodeTypes,
    ) {
    }

    #[\Override]
    public function supports(object $data, ?string $format, array $context): bool
    {
        return $data instanceof NodesSources;
    }

    /**
     * @param NodesSources $data
     */
    #[\Override]
    public function enrich(array $normalized, object $data, ?string $format, array $context): array
    {
        foreach (($this->nodeTypes)()->get($data->getNodeTypeName())?->getFields() ?? [] as $field) {
            $key = $field->getVarName();
            $getter = $field->getGetterName();
            if (!$field->isDocuments() || !isset($normalized[$key]) || !\is_array($normalized[$key]) || !method_exists($data, $getter)) {
                continue;
            }

            // Generated getters are buffered: same array, same keys as the normalized list.
            $removed = false;
            foreach ($data->$getter() as $index => $document) {
                if ($document instanceof BaseDocumentInterface && $document->isPrivate()) {
                    unset($normalized[$key][$index]);
                    $removed = true;
                }
            }
            if ($removed) {
                $normalized[$key] = array_values($normalized[$key]);
            }
        }

        return $normalized;
    }
}
