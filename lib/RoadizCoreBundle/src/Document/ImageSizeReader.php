<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;

/**
 * Reads an image size as it is displayed: with the configured image driver and its auto-orientation.
 */
final readonly class ImageSizeReader
{
    public function __construct(private ImageManager $imageManager)
    {
    }

    /**
     * @param resource|string $source
     *
     * @return array{int, int} width and height
     *
     * @throws ImageException when the source is not a readable image
     */
    public function read(mixed $source): array
    {
        $image = $this->imageManager->read($source);

        return [$image->width(), $image->height()];
    }
}
