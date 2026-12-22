<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use Intervention\Image\Exception\NotReadableException;

/**
 * Reads the dimensions of a stored image from its header, before it is decoded: a light file can hold an image too
 * large for the memory. The dimensions stored in database are never trusted.
 *
 * @internal
 */
final class ImageHeader
{
    /** Width x height of the largest image to decode. Allow about 8 bytes of memory per pixel. */
    public const MAX_DECODED_PIXELS = 64_000_000;

    /**
     * @param resource $stream closed once read
     *
     * @return array{int, int} width and height
     *
     * @throws NotReadableException when the file is not an image, or its dimensions are unknown
     */
    public static function readSize($stream): array
    {
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return self::parseSize($content);
    }

    /**
     * @param resource $stream closed once read
     *
     * @return resource the same content, to decode
     *
     * @throws NotReadableException when the file is not an image, or has too many or unknown pixels
     */
    public static function assertDecodable($stream)
    {
        $content = (string) stream_get_contents($stream);
        fclose($stream);
        [$width, $height] = self::parseSize($content);
        if (max($width, $height, $width * $height) > self::MAX_DECODED_PIXELS) {
            throw new NotReadableException(sprintf(
                'The image has too many pixels to be decoded, the limit is %d.',
                self::MAX_DECODED_PIXELS
            ));
        }

        $copy = fopen('php://temp', 'r+') ?: throw new \RuntimeException('Unable to open a temporary stream.');
        fwrite($copy, $content);
        rewind($copy);

        return $copy;
    }

    /**
     * @return array{int, int}
     */
    private static function parseSize(string $content): array
    {
        $size = @getimagesizefromstring($content);
        if ((false === $size || $size[0] < 1) && 'ftyp' === substr($content, 4, 4) && class_exists(\Imagick::class)) {
            // PHP does not read the dimensions of HEIC files before 8.5, nor of AVIF ones before 8.2.
            try {
                $image = new \Imagick();
                $image->pingImageBlob($content);
                $size = [$image->getImageWidth(), $image->getImageHeight()];
            } catch (\ImagickException) {
                $size = false;
            }
        }
        if (false === $size || $size[0] < 1 || $size[1] < 1) {
            throw new NotReadableException('The dimensions of the image are unknown.');
        }

        return [$size[0], $size[1]];
    }
}
