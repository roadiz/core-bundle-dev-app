<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A document (`/api/admin/documents`), private or not, with its translated metadata.
 *
 * @internal
 */
final readonly class AdminDocument implements AdminResourceInterface
{
    /**
     * @param array<string, mixed>|null                                                                                                           $hotspot
     * @param list<array{id: int|null, label: string|null}>                                                                                       $folders
     * @param list<array{id: int, locale: string, name: string|null, description: string|null, copyright: string|null, externalUrl: string|null}> $translations
     */
    public function __construct(
        private Document $document,
        public int $id,
        /** File name, empty for an embed without thumbnail. */
        public string $filename,
        public string $mimeType,
        /** Short type: `image`, `video`, `audio`, `pdf`… */
        public string $type,
        /** Whether the file is stored privately: a private document never has a public `url`. */
        public bool $private,
        public ?string $embedId,
        public ?string $embedPlatform,
        public int $imageWidth,
        public int $imageHeight,
        /** Audio or video duration, in seconds. */
        public int $mediaDuration,
        public ?string $imageAverageColor,
        /** File size, in bytes. */
        public ?int $filesize,
        /** Default focal point. */
        public ?array $hotspot,
        public ?string $imageCropAlignment,
        public ?\DateTime $copyrightValidSince,
        public ?\DateTime $copyrightValidUntil,
        /** Public URL of the original file, null for a private document or an embed without file. */
        public ?string $url,
        /**
         * Small image (320 px bounding box) of an image, or of the thumbnail of a video or an
         * embed; for a private image, a signed URL valid for 10 minutes. Null when there is none.
         */
        public ?string $thumbnailUrl,
        /** Id of the document this one is a thumbnail of, when readable. */
        public ?int $original,
        /** Folders the document is filed in. */
        public array $folders,
        /** Translated metadata, default translation first. */
        public array $translations,
        public ?\DateTime $createdAt,
        public ?\DateTime $updatedAt,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): Document
    {
        return $this->document;
    }
}
