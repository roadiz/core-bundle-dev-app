<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\DocumentFinderInterface;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Create documents from UploadedFile.
 *
 * Factory methods do not flush, only persist in order to use it in loops.
 */
final class DocumentFactory extends AbstractDocumentFactory
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        FilesystemOperator $documentsStorage,
        DocumentFinderInterface $documentFinder,
        LoggerInterface $logger,
        private readonly int $maxPixelSize = 0,
    ) {
        parent::__construct($documentsStorage, $documentFinder, $logger);
    }

    /**
     * The new image size is read right away from the file header, as the image editor reads it back from the
     * response. The raw document is the original of the previous file: like for a new upload, it is removed and
     * DocumentRawMessageHandler creates a new one only if the new file needs downscaling.
     */
    #[\Override]
    public function updateDocument(DocumentInterface $document): DocumentInterface
    {
        $rawDocument = $document->getRawDocument();
        $file = $this->getFile();
        if ($file instanceof UploadedFile && !$file->isValid()) {
            return parent::updateDocument($document);
        }
        // Read before parent::updateDocument() moves the local file to the storage. Not for an embed, whose size
        // the size handler keeps once set: left at 0, it is decoded by the handler.
        $headerSize = $document->isEmbed() ? null : $this->readHeaderSize($file);
        parent::updateDocument($document);

        if (null !== $headerSize && $document instanceof SizeableInterface) {
            $document->setImageWidth($headerSize[0]);
            $document->setImageHeight($headerSize[1]);
        }
        if (null === $rawDocument) {
            return $document;
        }
        $document->setRawDocument(null);
        // Not flushed here: Doctrine runs the update detaching it before the deletion.
        $this->managerRegistry->getManagerForClass(Document::class)?->remove($rawDocument);

        return $document;
    }

    /**
     * Image size read from the file header only: nothing is decoded during the request, whatever the image (huge,
     * animated…). Null when the displayed size is uncertain: DocumentSizeMessageHandler computes it asynchronously
     * with the configured driver and its auto-orientation.
     *
     * @return array{int, int}|null
     */
    private function readHeaderSize(File $file): ?array
    {
        $path = $file->getPathname();
        if ('' === $path) {
            return null;
        }
        $info = [];
        $size = @getimagesize($path, $info);
        if (false === $size) {
            return null;
        }
        [$width, $height] = [$size[0], $size[1]];
        // Larger images are downscaled asynchronously (DocumentRawMessageHandler), which changes their size.
        if ($this->maxPixelSize > 0 && ($width > $this->maxPixelSize || $height > $this->maxPixelSize)) {
            return null;
        }

        return match ($size[2]) {
            IMAGETYPE_GIF, IMAGETYPE_BMP => [$width, $height],
            IMAGETYPE_PNG => $this->hasPngOrientation($path) ? null : [$width, $height],
            IMAGETYPE_JPEG, IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM => $this->orientSize($path, $size[2], $info, $width, $height),
            default => null,
        };
    }

    /**
     * EXIF orientations 5 to 8 swap the width and height of auto-oriented images.
     *
     * @param array<string, string> $info getimagesize() APP segments
     *
     * @return array{int, int}|null
     */
    private function orientSize(string $path, int $imageType, array $info, int $width, int $height): ?array
    {
        if (\function_exists('exif_read_data')) {
            // Read like Intervention does when it auto-orients images.
            $exif = @exif_read_data($path, null, true);
            $orientation = false !== $exif ? (int) ($exif['IFD0']['Orientation'] ?? 1) : 1;

            return \in_array($orientation, [5, 6, 7, 8], true) ? [$height, $width] : [$width, $height];
        }
        // Without exif, only an APP1-free JPEG (JFIF, canvas exports) has a certain orientation: getimagesize() keeps the first APP1 only.
        if (IMAGETYPE_JPEG === $imageType && !isset($info['APP1'])) {
            return [$width, $height];
        }

        return null;
    }

    /**
     * Whether a PNG may carry an orientation, in the chunks before its image data: eXIf, orNT or an ImageMagick
     * "Raw profile type exif" text chunk. True when the file cannot be parsed.
     */
    private function hasPngOrientation(string $path): bool
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return true;
        }
        try {
            if ("\x89PNG\r\n\x1a\n" !== fread($handle, 8)) {
                return true;
            }
            while (8 === \strlen($header = (string) fread($handle, 8))) {
                /** @var array{length: int, type: string} $chunk */
                $chunk = unpack('Nlength/a4type', $header);
                if ('IDAT' === $chunk['type'] || 'IEND' === $chunk['type']) {
                    return false;
                }
                if ('eXIf' === $chunk['type'] || 'orNT' === $chunk['type']) {
                    return true;
                }
                $keyword = $chunk['length'] > 0 && \in_array($chunk['type'], ['tEXt', 'zTXt', 'iTXt'], true)
                    ? (string) fread($handle, min($chunk['length'], 21))
                    : '';
                if ('raw profile type exif' === strtolower($keyword)) {
                    return true;
                }
                // Skip the rest of the chunk data and its CRC.
                if (0 !== fseek($handle, $chunk['length'] - \strlen($keyword) + 4, SEEK_CUR)) {
                    return true;
                }
            }

            return true;
        } finally {
            fclose($handle);
        }
    }

    #[\Override]
    protected function persistDocument(DocumentInterface $document): void
    {
        $this->managerRegistry->getManagerForClass(Document::class)?->persist($document);
    }

    #[\Override]
    protected function createDocument(): DocumentInterface
    {
        return new Document();
    }
}
