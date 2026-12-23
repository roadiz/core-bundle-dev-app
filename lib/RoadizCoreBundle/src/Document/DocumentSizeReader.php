<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Intervention\Image\Exceptions\RuntimeException as ImageException;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SizeableInterface;
use RZ\Roadiz\Documents\StoredImageReader;

/**
 * Reads the size of a stored raster image, auto-oriented as the configured image driver does: decoded by
 * DocumentSizeMessageHandler, from the header only when a file is replaced during a request.
 */
final readonly class DocumentSizeReader
{
    // Enough for the header of common formats; an image whose size or EXIF data comes later is left to the handler.
    private const int HEADER_LENGTH = 1048576;
    // Image sizes are stored in signed SMALLINT columns.
    private const int MAX_STORED_SIZE = 32767;

    public function __construct(
        private StoredImageReader $imageReader,
        private FilesystemOperator $documentsStorage,
        private LoggerInterface $logger,
        private int $maxPixelSize,
    ) {
    }

    public function supports(DocumentInterface $document): bool
    {
        return $document instanceof SizeableInterface
            && null !== $document->getMountPath()
            && $document->isLocal()
            && $document->isImage()
            && !$document->isSvg();
    }

    /**
     * During a request, nothing is decoded: a huge or many-frame image (a light uniform PNG of 40000x40000 pixels, an
     * animated GIF) would exhaust the memory. The size is read from the header, and set only when its orientation is
     * certain: otherwise, or over the max pixel size, it is left unchanged. It is provisional either way:
     * DocumentSizeMessageHandler decodes the image and corrects it (except for an embed with a size, which keeps the
     * media size given by its platform).
     */
    public function readFromHeader(DocumentInterface $document): void
    {
        $this->readHeader($document, $this->maxPixelSize);
    }

    private function readHeader(DocumentInterface $document, int $maxSize): void
    {
        $mountPath = $document->getMountPath();
        if (!$document instanceof SizeableInterface || null === $mountPath || !$this->supports($document)) {
            return;
        }
        try {
            $stream = $this->documentsStorage->readStream($mountPath);
        } catch (FilesystemException) {
            return;
        }
        $header = (string) stream_get_contents($stream, self::HEADER_LENGTH);
        fclose($stream);
        $size = @getimagesizefromstring($header);
        if (false === $size || max($size[0], $size[1]) > $maxSize) {
            return;
        }
        $orientation = self::orientation($header, $size[2]);
        if (null === $orientation) {
            return;
        }
        // Rotated by a quarter turn once auto-oriented.
        $quarterTurn = \in_array($orientation, [5, 6, 7, 8], true);
        $document->setImageWidth($quarterTurn ? $size[1] : $size[0]);
        $document->setImageHeight($quarterTurn ? $size[0] : $size[1]);
    }

    /**
     * @return int|null the EXIF orientation, 1 when there is none, null when it is not certain
     */
    private static function orientation(string $header, int $imageType): ?int
    {
        switch ($imageType) {
            case \IMAGETYPE_GIF:
            case \IMAGETYPE_BMP:
                return 1;
            case \IMAGETYPE_PNG:
                // Orientation chunks (EXIF, ImageMagick orNT and raw EXIF profile) come before the image data.
                $data = strpos($header, 'IDAT');
                if (false === $data) {
                    return null;
                }
                $chunks = substr($header, 0, $data);
                foreach (['eXIf', 'orNT', 'Raw profile type exif'] as $orientationChunk) {
                    if (str_contains($chunks, $orientationChunk)) {
                        return null;
                    }
                }

                return 1;
            case \IMAGETYPE_JPEG:
                // EXIF data is in the first segments.
                if (!str_contains($header, "Exif\x00\x00")) {
                    return 1;
                }
                // no break
            case \IMAGETYPE_TIFF_II:
            case \IMAGETYPE_TIFF_MM:
                if (!\function_exists('exif_read_data')) {
                    return null;
                }
                $stream = fopen('php://memory', 'r+');
                if (false === $stream) {
                    return null;
                }
                fwrite($stream, $header);
                rewind($stream);
                // As Intervention reads it: the orientation of the main image (IFD0), not of its thumbnail (IFD1).
                $exif = @exif_read_data($stream, null, true);
                fclose($stream);
                if (!\is_array($exif)) {
                    return null;
                }
                $orientation = $exif['IFD0']['Orientation'] ?? null;

                return \is_numeric($orientation) ? (int) $orientation : 1;
            default:
                return null;
        }
    }

    /**
     * Sets the size of the document image, or leaves it unchanged when the document is not supported or its file
     * is not a readable image. An image with too many pixels to be decoded (StoredImageReader)
     * gets the size of its header, when certain, even over the max pixel size: it is not downscaled either.
     */
    public function read(DocumentInterface $document): void
    {
        $mountPath = $document->getMountPath();
        if (!$document instanceof SizeableInterface || null === $mountPath || !$this->supports($document)) {
            return;
        }

        try {
            [$width, $height] = $this->imageReader->readSize($mountPath);
            $document->setImageWidth($width);
            $document->setImageHeight($height);
        } catch (ImageException|FilesystemException $exception) {
            $this->logger->warning('Document file is not a readable image.', [
                'path' => $mountPath,
                'message' => $exception->getMessage(),
            ]);
            $this->readHeader($document, self::MAX_STORED_SIZE);
        }
    }
}
