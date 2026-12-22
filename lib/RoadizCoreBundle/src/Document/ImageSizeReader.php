<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;
use RZ\Roadiz\Documents\StoredImageReader;

/**
 * Reads an image size as it is displayed: with the configured image driver and its auto-orientation, unless it has too
 * many or unknown pixels (StoredImageReader).
 */
final readonly class ImageSizeReader
{
    public function __construct(
        private ImageManager $imageManager,
        private int $maxDecodedPixels = StoredImageReader::DEFAULT_MAX_PIXELS,
    ) {
    }

    /**
     * @param resource|string $source stream, content or path of the image
     *
     * @return array{int, int} width and height
     *
     * @throws ImageException when the source is not a readable image
     */
    public function read(mixed $source): array
    {
        if (\is_string($source)) {
            $content = is_file($source) ? (string) file_get_contents($source) : $source;
        } else {
            $content = (string) stream_get_contents($source);
        }

        return StoredImageReader::size($this->imageManager, $content, $this->maxDecodedPixels);
    }
}
