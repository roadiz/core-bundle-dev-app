<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/documents/download` (DocumentDownloadProcessor): the documents to archive.
 *
 * @internal
 */
final readonly class AdminDocumentDownloadInput
{
    public function __construct(
        /** @var list<int> document ids, each archived once */
        #[Assert\Count(min: 1)]
        #[Assert\All([new Assert\Type('int'), new Assert\Positive()])]
        public array $ids = [],
    ) {
    }

    /**
     * An unsaved document: the subject of the DocumentVoter::DOWNLOAD gate (its role); the processor then votes
     * READ, READ_PRIVATE and DOWNLOAD on each requested document.
     */
    #[Ignore]
    public function getEntity(): Document
    {
        return new Document();
    }
}
