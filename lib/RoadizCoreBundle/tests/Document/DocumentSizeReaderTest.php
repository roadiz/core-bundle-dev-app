<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\DocumentSizeReader;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSizeMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\StoredImageReader;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * During a request, the size is read from the header only, never decoded, and set only when its orientation is
 * certain. DocumentSizeMessageHandler always decodes the image, auto-oriented, and corrects that size.
 */
final class DocumentSizeReaderTest extends TestCase
{
    // A big-endian TIFF with one IFD entry: Orientation = 6.
    private const string EXIF_ORIENTATION_6 = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";

    /**
     * @return iterable<string, array{string, string, array{int, int}}>
     */
    public static function headerProvider(): iterable
    {
        yield 'PNG' => ['png', self::png(), [2, 1]];
        yield 'JPEG' => ['jpg', self::jpeg(), [2, 1]];
        // Orientation 6: 1x2 once auto-oriented, unknown without the exif extension.
        yield 'oriented JPEG' => ['jpg', self::jpeg(rotated: true), \function_exists('exif_read_data') ? [1, 2] : [0, 0]];
        yield 'over the max pixel size' => ['png', self::png(width: 11), [0, 0]];
        yield 'not an image' => ['png', 'not an image', [0, 0]];
        yield 'PNG with eXIf' => ['png', self::pngWithChunk('eXIf', self::EXIF_ORIENTATION_6), [0, 0]];
        // ImageMagick orients a PNG with its own chunks.
        yield 'PNG with orNT' => ['png', self::pngWithChunk('orNT', "\x06"), [0, 0]];
        yield 'PNG with a raw EXIF profile' => ['png', self::pngWithChunk('tEXt', "Raw profile type exif\x00exif\n"), [0, 0]];
        if (class_exists(\Imagick::class)) {
            yield 'animated GIF' => ['gif', self::animatedGif(), [3, 2]];
        }
        if (null !== $orientedPng = self::orientedPng()) {
            yield 'PNG oriented by ImageMagick' => ['png', $orientedPng, [0, 0]];
        }
    }

    /**
     * @dataProvider headerProvider
     *
     * @param array{int, int} $expected
     */
    public function testRequestReadsTheHeaderOnly(string $extension, string $content, array $expected): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('config')->willReturn(new Config());
        $driver->expects($this->never())->method('handleInput');
        $document = $this->document($extension);
        $storage = $this->storage($content);

        (new DocumentSizeReader(new StoredImageReader(new ImageManager($driver), $storage), $storage, new NullLogger(), maxPixelSize: 10))->readFromHeader($document);

        self::assertSame($expected, [$document->getImageWidth(), $document->getImageHeight()]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function orientedImageProvider(): iterable
    {
        yield 'JPEG' => ['jpg', self::jpeg(rotated: true)];
        if (null !== $orientedPng = self::orientedPng()) {
            yield 'PNG' => ['png', $orientedPng];
        }
    }

    /**
     * @dataProvider orientedImageProvider
     */
    public function testHandlerReadAutoOrientsWithImagick(string $extension, string $content): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick is not available.');
        }
        $document = $this->document($extension);
        $storage = $this->storage($content);

        (new DocumentSizeReader(new StoredImageReader(ImageManager::imagick(), $storage), $storage, new NullLogger(), maxPixelSize: 10))->read($document);

        // A 2x1 image with orientation 6 is displayed as 1x2.
        self::assertSame([1, 2], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testAnimationWithTooManyPixelsKeepsTheSizeOfItsHeader(): void
    {
        if (!\function_exists('imagegif')) {
            self::markTestSkipped('GD is not available.');
        }
        $document = $this->document('gif');
        $storage = $this->storage(self::animatedGif());
        $reader = new StoredImageReader(new ImageManager(Driver::class), $storage, maxDecodedPixels: 10);

        (new DocumentSizeReader($reader, $storage, new NullLogger(), maxPixelSize: 10))->read($document);

        self::assertSame([3, 2], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testHandlerCorrectsAWrongSize(): void
    {
        $document = $this->document('png');
        $document->setImageWidth(800)->setImageHeight(600);
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createMock(ObjectManager::class));
        $storage = $this->storage(self::png());
        $handler = new DocumentSizeMessageHandler(
            new DocumentSizeReader(new StoredImageReader(new ImageManager(Driver::class), $storage), $storage, new NullLogger(), maxPixelSize: 10),
            new LockFactory(new InMemoryStore()),
            $managerRegistry,
            new NullLogger(),
            $storage,
        );

        $handler(new DocumentSizeMessage(1));

        // The size read from the header on replacement is provisional: the handler always decodes the image.
        self::assertSame([2, 1], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testHandlerKeepsTheMediaSizeOfAnEmbed(): void
    {
        $document = $this->document('png');
        $document->setEmbedPlatform('vimeo')->setEmbedId('1');
        $document->setImageWidth(1920)->setImageHeight(1080);
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createMock(ObjectManager::class));
        $storage = $this->storage(self::png());
        $handler = new DocumentSizeMessageHandler(
            new DocumentSizeReader(new StoredImageReader(new ImageManager(Driver::class), $storage), $storage, new NullLogger(), maxPixelSize: 10),
            new LockFactory(new InMemoryStore()),
            $managerRegistry,
            new NullLogger(),
            $storage,
        );

        $handler(new DocumentSizeMessage(1));

        // The stored file of an embed is its thumbnail: the media size from the platform wins.
        self::assertSame([1920, 1080], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    private function document(string $extension): Document
    {
        return (new Document())->setFolder('folder')->setFilename('image.'.$extension)->setMimeType(match ($extension) {
            'jpg' => 'image/jpeg',
            'gif' => 'image/gif',
            default => 'image/png',
        });
    }

    private function storage(string $content): FilesystemOperator
    {
        $storage = $this->createMock(FilesystemOperator::class);
        // A new stream on each read: readers close theirs.
        $storage->method('readStream')->willReturnCallback(static function () use ($content) {
            $stream = fopen('php://memory', 'r+');
            \assert(\is_resource($stream));
            fwrite($stream, $content);
            rewind($stream);

            return $stream;
        });

        return $storage;
    }

    /**
     * @param positive-int $width
     */
    private static function png(int $width = 2): string
    {
        $image = imagecreatetruecolor($width, 1);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * A 2x1 PNG with an eXIf chunk holding Orientation = 6, after IHDR.
     */
    private static function pngWithChunk(string $type, string $data): string
    {
        $png = self::png();
        $chunk = pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        // Signature (8 bytes), then IHDR: length, type, 13 bytes of data, CRC.
        $offset = 8 + 4 + 4 + 13 + 4;

        return substr($png, 0, $offset).$chunk.substr($png, $offset);
    }

    /**
     * A 2x1 JPEG, rotated with an EXIF APP1 segment holding Orientation = 6 (big-endian TIFF, one IFD entry).
     */
    private static function jpeg(bool $rotated = false): string
    {
        $image = imagecreatetruecolor(2, 1);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        if (!$rotated) {
            return $jpeg;
        }
        $exif = "Exif\x00\x00".self::EXIF_ORIENTATION_6;
        // After SOI and the JFIF APP0 segment.
        $app0Length = unpack('n', substr($jpeg, 4, 2));
        \assert(\is_array($app0Length));
        $offset = 4 + (int) $app0Length[1];

        return substr($jpeg, 0, $offset)."\xFF\xE1".pack('n', \strlen($exif) + 2).$exif.substr($jpeg, $offset);
    }

    /**
     * A 2x1 PNG oriented by Imagick (Orientation = 6), or null when this ImageMagick does not store the orientation
     * of a PNG (it depends on its version).
     */
    private static function orientedPng(): ?string
    {
        if (!class_exists(\Imagick::class)) {
            return null;
        }
        $image = new \Imagick();
        $image->newImage(2, 1, 'white');
        $image->setImageFormat('png');
        $image->setImageOrientation(\Imagick::ORIENTATION_RIGHTTOP);
        $png = $image->getImagesBlob();
        $read = new \Imagick();
        $read->readImageBlob($png);

        return \Imagick::ORIENTATION_RIGHTTOP === $read->getImageOrientation() ? $png : null;
    }

    /**
     * A 3x2 GIF of three frames.
     */
    private static function animatedGif(): string
    {
        $gif = new \Imagick();
        foreach (['red', 'green', 'blue'] as $color) {
            $frame = new \Imagick();
            $frame->newImage(3, 2, $color);
            $frame->setImageFormat('gif');
            $gif->addImage($frame);
        }
        $gif->setFormat('gif');

        return $gif->getImagesBlob();
    }
}
