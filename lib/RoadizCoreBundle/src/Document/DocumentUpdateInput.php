<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Form\Constraint\ValidHotspotJson;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Editable metadata of a document. Its file is replaced with DocumentFileReplacer.
 */
final class DocumentUpdateInput
{
    /**
     * @param list<Document> $thumbnails
     * @param list<Folder>   $folders
     */
    public function __construct(
        #[Assert\Length(max: 250)]
        public string $filename = '',
        public bool $private = false,
        #[Assert\Length(max: 250)]
        public ?string $embedId = null,
        #[Assert\Length(max: 100)]
        public ?string $embedPlatform = null,
        #[Assert\Length(max: 7)]
        public ?string $imageAverageColor = null,
        public int $imageWidth = 0,
        public int $imageHeight = 0,
        public int $mediaDuration = 0,
        #[Assert\Choice(choices: [
            'top-left',
            'top',
            'top-right',
            'left',
            'center',
            'right',
            'bottom-left',
            'bottom',
            'bottom-right',
        ])]
        public ?string $imageCropAlignment = null,
        #[ValidHotspotJson]
        public ?array $hotspot = null,
        public ?\DateTime $createdAt = null,
        public ?\DateTime $copyrightValidSince = null,
        public ?\DateTime $copyrightValidUntil = null,
        public array $thumbnails = [],
        public array $folders = [],
    ) {
    }

    public static function fromDocument(Document $document): self
    {
        return new self(
            $document->getFilename(),
            $document->isPrivate(),
            $document->getEmbedId(),
            $document->getEmbedPlatform(),
            $document->getImageAverageColor(),
            $document->getImageWidth(),
            $document->getImageHeight(),
            $document->getMediaDuration(),
            $document->getImageCropAlignment(),
            $document->getHotspot(),
            self::copy($document->getCreatedAt()),
            self::copy($document->getCopyrightValidSince()),
            self::copy($document->getCopyrightValidUntil()),
            array_values(array_filter($document->getThumbnails()->toArray(), fn (mixed $thumbnail) => $thumbnail instanceof Document)),
            array_values(array_filter($document->getFolders()->toArray(), fn (mixed $folder) => $folder instanceof Folder)),
        );
    }

    private static function copy(?\DateTime $date): ?\DateTime
    {
        return null !== $date ? clone $date : null;
    }
}
