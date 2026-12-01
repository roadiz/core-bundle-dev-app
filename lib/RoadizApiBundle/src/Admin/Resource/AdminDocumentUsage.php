<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Where a document is used (`/api/admin/documents/{id}/usage`), limited to what the user may read.
 */
final readonly class AdminDocumentUsage implements AdminResourceInterface
{
    /**
     * @param list<array{node: int|null, locale: string, title: string|null, field: string}> $nodes
     * @param list<array{id: int|null, label: string}>                                       $tags
     * @param list<array{id: int|null, label: string}>                                       $attributes
     * @param list<array{id: int|null, customForm: int|null, label: string}>                 $customFormAnswers
     */
    public function __construct(
        private Document $document,
        /** Document id. */
        public int $id,
        /** Node-source fields holding the document, on nodes the user may read. */
        public array $nodes,
        /** Tags whose translations hold the document. */
        public array $tags,
        /** Attributes holding the document (with ROLE_ACCESS_ATTRIBUTES). */
        public array $attributes,
        /** Custom form answers the document is attached to. */
        public array $customFormAnswers,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Document
    {
        return $this->document;
    }
}
