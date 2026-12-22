<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use Intervention\Image\Imagick\Driver as ImagickDriver;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

/**
 * Decodes a stored image, only once the dimensions read from its header are known and allowed: a light file can
 * hold an image too large for the memory. The dimensions stored in database are never trusted.
 */
final readonly class StoredImageReader
{
    public const DEFAULT_MAX_PIXELS = 64_000_000;
    // Memory used by a frame, in pixels, whatever its size.
    private const FRAME_COST = 10_000;

    public function __construct(
        private ImageManager $imageManager,
        private FilesystemOperator $documentsStorage,
        private int $maxDecodedPixels = self::DEFAULT_MAX_PIXELS,
    ) {
    }

    /**
     * @throws FilesystemException
     * @throws NotReadableException when the file is not a readable image, or has too many or unknown pixels
     */
    public function read(string $mountPath): Image
    {
        $content = $this->getContent($mountPath);
        [$width, $height] = $this->getSize($content);
        $pixels = $width * $height;
        // Imagick decodes all the pages of a file, whose dimensions may differ from the first one.
        if (max($width, $height, $pixels) <= $this->maxDecodedPixels && $this->usesImagick()) {
            $pixels = $this->ping($content)[2];
        }
        if (max($width, $height, $pixels) > $this->maxDecodedPixels) {
            throw new NotReadableException(sprintf('The image has too many pixels to be decoded, the limit is %d.', $this->maxDecodedPixels));
        }

        // A string could be understood as a path or a URL. The image manager closes the stream.
        $stream = fopen('php://temp', 'r+') ?: throw new \RuntimeException('Unable to open a temporary stream.');
        fwrite($stream, $content);
        unset($content);

        return $this->imageManager->make($stream);
    }

    /**
     * The image is not decoded: its header is enough.
     *
     * @return array{int, int} width and height
     *
     * @throws FilesystemException
     * @throws NotReadableException when the file is not an image, or its dimensions are unknown
     */
    public function readSize(string $mountPath): array
    {
        return $this->getSize($this->getContent($mountPath));
    }

    private function getContent(string $mountPath): string
    {
        $stream = $this->documentsStorage->readStream($mountPath);
        try {
            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{int, int}
     */
    private function getSize(string $content): array
    {
        $size = @getimagesizefromstring($content);
        // HEIC files are not read by getimagesizefromstring() before PHP 8.5.
        if (false === $size && 'ftyp' === substr($content, 4, 4) && $this->usesImagick()) {
            $size = $this->ping($content);
        }
        if (false === $size || $size[0] < 1 || $size[1] < 1) {
            throw new NotReadableException('The dimensions of the image are unknown.');
        }

        return [$size[0], $size[1]];
    }

    private function usesImagick(): bool
    {
        $driver = $this->imageManager->config['driver'] ?? null;

        return $driver instanceof ImagickDriver || (\is_string($driver) && 'imagick' === strtolower($driver));
    }

    /**
     * Reads the dimensions of every page, without their pixels.
     *
     * @return array{int, int, int} width and height of the first page, pixels of all pages once decoded
     */
    private function ping(string $content): array
    {
        try {
            $image = new \Imagick();
            $image->pingImageBlob($content);
            $framePixels = 0;
            $size = null;
            foreach ($image as $frame) {
                $canvas = $frame->getImagePage();
                $size ??= [$frame->getImageWidth(), $frame->getImageHeight()];
                $framePixels = max($framePixels, $frame->getImageWidth() * $frame->getImageHeight(), $canvas['width'] * $canvas['height']);
            }
            $frames = $image->getNumberImages();
        } catch (\ImagickException $exception) {
            throw new NotReadableException('The image is not readable.', 0, $exception);
        }

        return [$size[0] ?? 0, $size[1] ?? 0, $frames * $framePixels + ($frames - 1) * self::FRAME_COST];
    }
}
