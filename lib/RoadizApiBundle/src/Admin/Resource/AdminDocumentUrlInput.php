<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/documents/import` (DocumentUploader::import) and `POST /api/admin/documents/embed`
 * (DocumentEmbedder).
 *
 * @internal
 */
final readonly class AdminDocumentUrlInput
{
    public function __construct(
        /** File URL (import, http or https), or media page URL (embed). */
        #[Assert\NotBlank]
        #[Assert\Length(max: 2048)]
        public string $url,
        /** Id of the folder to file the document(s) in. */
        public ?int $folder = null,
        /** Import only: store the file again even when a readable public document already stores it. */
        public bool $allowDuplicates = false,
    ) {
    }

    /**
     * The document to create, unsaved: the subject of DocumentVoter::CREATE.
     */
    #[Ignore]
    public function getEntity(): Document
    {
        return new Document();
    }
}
