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
        $pixels = (int) ceil($pixels * $this->jpegCost($content));
        if (max($width, $height, $pixels) > $this->maxDecodedPixels) {
            throw new NotReadableException(sprintf('Decoding the image takes too much memory, the limit is %d pixels.', $this->maxDecodedPixels));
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

    /**
     * libjpeg keeps the coefficients of the whole image when it comes in several scans (progressive JPEG): 2 bytes for
     * each sample, that PHP does not count in memory_limit, on top of the 4 bytes of a decoded pixel.
     *
     * @return float memory taken by a pixel, 1.0 being a decoded pixel alone
     */
    private function jpegCost(string $content): float
    {
        if (!str_starts_with($content, "\xFF\xD8\xFF")) {
            return 1.0;
        }
        $components = 0;
        $samples = 0.0;
        $progressive = false;
        $length = \strlen($content);
        $offset = 2;
        while ($offset + 4 <= $length) {
            $marker = \ord($content[$offset + 1]);
            // As libjpeg, skip the bytes before a marker, which may be preceded by several FF.
            if ("\xFF" !== $content[$offset] || 0xFF === $marker || 0x00 === $marker) {
                ++$offset;
                continue;
            }
            // Markers without content.
            if (0x01 === $marker || ($marker >= 0xD0 && $marker <= 0xD8)) {
                $offset += 2;
                continue;
            }
            if ($marker >= 0xC0 && $marker <= 0xCF && !\in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                $progressive = \in_array($marker, [0xC2, 0xC6, 0xCA, 0xCE], true);
                $components = \ord($content[$offset + 9] ?? "\x00");
                $factors = [];
                for ($component = 0; $component < $components; ++$component) {
                    $factors[] = \ord($content[$offset + 11 + 3 * $component] ?? "\x11");
                }
                $horizontal = array_map(static fn (int $factor): int => max(1, $factor >> 4), $factors);
                $vertical = array_map(static fn (int $factor): int => max(1, $factor & 0x0F), $factors);
                $samples = [] === $factors ? 0.0 : array_sum(array_map(static fn (int $h, int $v): int => $h * $v, $horizontal, $vertical)) / (max($horizontal) * max($vertical));
            } elseif (0xDA === $marker) {
                // The first scan: the coefficients are kept unless it has all the components.
                $progressive = $progressive || \ord($content[$offset + 4] ?? "\x00") < $components;
                break;
            }
            $offset += 2 + max(2, 256 * \ord($content[$offset + 2]) + \ord($content[$offset + 3]));
        }

        return $progressive ? 1.0 + $samples / 2 : 1.0;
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
