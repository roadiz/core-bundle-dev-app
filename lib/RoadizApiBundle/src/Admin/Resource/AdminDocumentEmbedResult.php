<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Response of `POST /api/admin/documents/embed`.
 *
 * @internal
 */
final readonly class AdminDocumentEmbedResult
{
    /**
     * @param list<AdminDocument> $documents
     */
    public function __construct(
        /** Created or reused documents, as `/api/admin/documents/{id}`: one per episode for a podcast feed. */
        #[ApiProperty(readableLink: true)]
        public array $documents,
    ) {
    }
}
