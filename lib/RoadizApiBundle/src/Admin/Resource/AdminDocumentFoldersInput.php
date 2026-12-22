<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PUT /api/admin/documents/{id}/folders` (DocumentFolderLinker::setFolders): the folders of the document,
 * replacing the current ones.
 *
 * @internal
 */
final readonly class AdminDocumentFoldersInput
{
    /**
     * @param list<mixed> $folders validated as positive integers: the serializer does not check collection items
     */
    public function __construct(
        /** Folder ids (a repeated id is kept once); `[]` to remove the document from every folder. */
        #[Assert\All([new Assert\NotNull(), new Assert\Type('integer'), new Assert\Positive()])]
        public array $folders,
    ) {
    }
}
