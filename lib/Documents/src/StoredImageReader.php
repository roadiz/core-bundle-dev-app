<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use Intervention\Image\Decoders\BinaryImageDecoder;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

/**
 * Decodes a stored image, only once the dimensions read from its header are known and allowed: a light file can
 * hold an image too large for the memory. The dimensions stored in database are never trusted.
 */
final readonly class StoredImageReader
{
    public const int DEFAULT_MAX_PIXELS = 64_000_000;
    // Memory used by a frame, in pixels, whatever its size.
    private const int FRAME_COST = 10_000;
    /** Image sizes are stored in signed SMALLINT columns. */
    private const int MAX_STORED_SIZE = 32767;

    public function __construct(
        private ImageManager $imageManager,
        private FilesystemOperator $documentsStorage,
        private int $maxDecodedPixels = self::DEFAULT_MAX_PIXELS,
    ) {
    }

    /**
     * @param int|null $maxPixels a lower limit than the configured one, all frames included
     *
     * @throws FilesystemException
     * @throws ImageException      when the file is not a readable image, or has too many or unknown pixels
     */
    public function read(string $mountPath, ?int $maxPixels = null): ImageInterface
    {
        $stream = $this->documentsStorage->readStream($mountPath);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return self::decode($this->imageManager, $content, min($this->maxDecodedPixels, $maxPixels ?? $this->maxDecodedPixels));
    }

    /**
     * @return array{int, int} width and height
     *
     * @throws FilesystemException
     * @throws ImageException      when the file is not a readable image, or has too many or unknown pixels
     */
    public function readSize(string $mountPath): array
    {
        $stream = $this->documentsStorage->readStream($mountPath);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return self::size($this->imageManager, $content, $this->maxDecodedPixels);
    }

    /**
     * @return array{int, int} width and height
     *
     * @throws ImageException when the content is not a readable image, or has too many or unknown pixels
     */
    public static function size(ImageManager $imageManager, string $content, int $maxPixels = self::DEFAULT_MAX_PIXELS): array
    {
        // Never rotated: the header is enough, whatever the number of frames.
        $size = @getimagesizefromstring($content);
        if (false !== $size && max($size[0], $size[1]) > self::MAX_STORED_SIZE) {
            throw new DecoderException(sprintf('The image is too large for its size to be stored: %d x %d.', $size[0], $size[1]));
        }
        if (false !== $size && (\IMAGETYPE_GIF === $size[2] || (\IMAGETYPE_WEBP === $size[2] && !str_contains($content, 'EXIF')))) {
            return [$size[0], $size[1]];
        }
        $image = self::decode($imageManager, $content, $maxPixels);

        return [$image->width(), $image->height()];
    }

    /**
     * @throws ImageException when the content is not a readable image, or has too many or unknown pixels
     */
    public static function decode(ImageManager $imageManager, string $content, int $maxPixels = self::DEFAULT_MAX_PIXELS): ImageInterface
    {
        $pixels = self::countPixels($content, $maxPixels, $imageManager->driver() instanceof ImagickDriver);
        if (null === $pixels) {
            throw new DecoderException('The dimensions of the image are unknown: it is not decoded.');
        }
        if ($pixels > $maxPixels) {
            throw new DecoderException(sprintf('The image has too many pixels to be decoded: %d, the limit is %d.', $pixels, $maxPixels));
        }

        return $imageManager->read($content, BinaryImageDecoder::class);
    }

    /**
     * @return int|null the pixels of all frames once decoded, null when they are unknown
     */
    private static function countPixels(string $content, int $limit, bool $usesImagick): ?int
    {
        $size = @getimagesizefromstring($content);
        if (false === $size) {
            // HEIC files are not read by getimagesizefromstring() before PHP 8.5.
            return 'ftyp' === substr($content, 4, 4) && $usesImagick ? self::pingPixels($content) : null;
        }
        [$width, $height, $type] = $size;
        if (max($width, $height) > $limit) {
            return max($width, $height);
        }
        $pixels = match ($type) {
            \IMAGETYPE_GIF => self::countGifPixels($content, $width * $height),
            \IMAGETYPE_WEBP => self::addFrames($width * $height, substr_count($content, 'ANMF')),
            default => $width * $height,
        };
        // Imagick decodes all the pages of a file, whose dimensions may differ from the first one.
        if ($pixels <= $limit && $usesImagick) {
            $pixels = self::pingPixels($content);
        }

        return $pixels > 0 ? $pixels : null;
    }

    private static function addFrames(int $framePixels, int $frames): int
    {
        return max(1, $frames) * $framePixels + max(0, $frames - 1) * self::FRAME_COST;
    }

    /**
     * Reads the dimensions of every page, without their pixels.
     */
    private static function pingPixels(string $content): ?int
    {
        try {
            $image = new \Imagick();
            $image->pingImageBlob($content);
            $framePixels = 0;
            foreach ($image as $frame) {
                $canvas = $frame->getImagePage();
                $framePixels = max($framePixels, $frame->getImageWidth() * $frame->getImageHeight(), $canvas['width'] * $canvas['height']);
            }

            return self::addFrames($framePixels, $image->getNumberImages());
        } catch (\ImagickException) {
            return null;
        }
    }

    /**
     * A frame is decoded with its own dimensions, then drawn on the canvas. Reads the blocks of the file as image
     * libraries do: unexpected bytes between two blocks are skipped.
     */
    private static function countGifPixels(string $content, int $canvasPixels): int
    {
        // An optional color table follows the 13 bytes of the header.
        $colorTable = static fn (int $flags): int => 0 !== ($flags & 0x80) ? 3 * 2 ** (($flags & 0x07) + 1) : 0;
        $offset = 13 + $colorTable(\ord($content[10] ?? "\x00"));
        $length = \strlen($content);
        $framePixels = $canvasPixels;
        $frames = 0;
        while ($offset < $length && ';' !== $content[$offset]) {
            if (',' === $content[$offset] && $offset + 9 < $length) {
                // Image descriptor, color table, then one byte before the image data.
                ++$frames;
                $framePixels = max($framePixels, (\ord($content[$offset + 5]) + 256 * \ord($content[$offset + 6])) * (\ord($content[$offset + 7]) + 256 * \ord($content[$offset + 8])));
                $offset += 11 + $colorTable(\ord($content[$offset + 9]));
            } elseif ('!' === $content[$offset]) {
                $offset += 2;
            } else {
                ++$offset;
                continue;
            }
            // Data blocks, until an empty one.
            while ($offset < $length && "\x00" !== $content[$offset]) {
                $offset += 1 + \ord($content[$offset]);
            }
            ++$offset;
        }

        return self::addFrames($framePixels, $frames);
    }
}
