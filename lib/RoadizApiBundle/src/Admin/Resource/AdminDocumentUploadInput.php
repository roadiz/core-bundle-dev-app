<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Multipart body of `POST /api/admin/documents` (DocumentUploader), read by DocumentUploadProvider.
 *
 * @internal
 */
final readonly class AdminDocumentUploadInput
{
    public function __construct(
        /** The `file` part. */
        #[Assert\NotNull(message: 'Send the file as the "file" part of a multipart/form-data body.')]
        public ?UploadedFile $file = null,
        /** Id of the folder to file the document in. */
        public ?int $folder = null,
        /** Store the file again even when a readable public document already stores it. */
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
