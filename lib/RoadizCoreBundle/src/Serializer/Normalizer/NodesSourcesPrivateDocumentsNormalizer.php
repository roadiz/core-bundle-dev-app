<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Serializer\Normalizer;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Removes private documents from NodesSources documents fields: like /api/documents,
 * API output never exposes private documents.
 */
final class NodesSourcesPrivateDocumentsNormalizer extends AbstractPathNormalizer
{
    /**
     * @param \Closure(): NodeTypes $nodeTypes closure: NodeTypes loads node-types with the Serializer
     */
    public function __construct(
        NormalizerInterface $decorated,
        UrlGeneratorInterface $urlGenerator,
        Stopwatch $stopwatch,
        #[AutowireServiceClosure(NodeTypes::class)]
        private readonly \Closure $nodeTypes,
    ) {
        parent::__construct($decorated, $urlGenerator, $stopwatch);
    }

    /**
     * @return array|\ArrayObject|bool|float|int|mixed|string|null
     *
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
    {
        $normalized = $this->decorated->normalize($object, $format, $context);
        if (!$object instanceof NodesSources || !\is_array($normalized)) {
            return $normalized;
        }

        foreach (($this->nodeTypes)()->get($object->getNodeTypeName())?->getFields() ?? [] as $field) {
            $key = $field->getVarName();
            $getter = $field->getGetterName();
            if (!$field->isDocuments() || !isset($normalized[$key]) || !\is_array($normalized[$key]) || !method_exists($object, $getter)) {
                continue;
            }

            // Generated getters are buffered: same array, same keys as the normalized list.
            $removed = false;
            foreach ($object->$getter() as $index => $document) {
                if ($document instanceof DocumentInterface && $document->isPrivate()) {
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
