<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Node-sources as CSV, one row per node-source with its fields, URLs, tags and documents, as the back-office node and
 * search exports. The caller selects and votes the node-sources.
 */
final readonly class NodesSourcesCsvExporter
{
    public const array GROUPS = ['nodes_sources', 'urls', 'tag_base', 'document_display'];

    public function __construct(
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * @param iterable<NodesSources> $sources
     * @param array<string, mixed>   $context CSV encoder and normalizer options (delimiter, formula escaping…)
     */
    public function export(iterable $sources, array $context = []): string
    {
        return $this->serializer->serialize($sources, 'csv', [...$context, 'groups' => self::GROUPS]);
    }
}
