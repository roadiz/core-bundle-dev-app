<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\MountManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAverageColorMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentRawMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentAverageColorMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentRawMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSizeMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\DownscaleImageManager;
use RZ\Roadiz\Documents\StoredImageReader;

/**
 * The dimensions of a stored image are read from its header, and it is not decoded when they are too large or
 * unknown. Images are crafted headers, without image data.
 */
final class StoredImageReaderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedProvider(): iterable
    {
        yield 'PNG over the limit' => [self::pngHeader(1001, 1000)];
        yield 'very large PNG' => [self::pngHeader(50000, 50000)];
        yield 'GIF over the limit' => [self::gif(1001, 1000, 1)];
        // 600 000 pixels, and the coefficients of 3 full samples per pixel: 2.5 times the memory.
        yield 'progressive JPEG over the limit with its coefficients' => [self::jpeg(1000, 600, 0xC2, 0x11)];
        yield 'JPEG in several scans' => [self::jpeg(1000, 600, 0xC0, 0x11, scanComponents: 1)];
        yield 'not an image' => ['not an image'];
        yield 'empty file' => [''];
        yield 'URL' => ['https://images.test/image.png'];
        yield 'unknown dimensions' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00"];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testImageIsRefusedBeforeDecoding(string $content): void
    {
        $this->expectException(NotReadableException::class);
        (new StoredImageReader($this->unusedImageManager(), $this->storage($content), 1_000_000))->read('image');
    }

    public function testSizeOfATooLargeJpegIsReadFromItsHeader(): void
    {
        $reader = new StoredImageReader($this->unusedImageManager(), $this->storage(self::jpeg(3000, 600, 0xC2, 0x11)), 1_000_000);

        self::assertSame([3000, 600], $reader->readSize('image'));
    }

    /**
     * GD decodes the first frame of an animation only, and Imagick all of them.
     */
    public function testFramesAreCountedWithImagick(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick is not available.');
        }
        $animation = self::gif(1000, 1000, 2);
        // GD returns the frame, not its canvas.
        self::assertSame(1, (new StoredImageReader(new ImageManager(['driver' => 'gd']), $this->storage($animation), 1_000_000))->read('image')->width());

        $this->expectException(NotReadableException::class);
        (new StoredImageReader($this->unusedImageManager('imagick'), $this->storage($animation), 1_000_000))->read('image');
    }

    public function testPagesOfAnyDimensionsAreCountedWithImagick(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick is not available.');
        }
        $tiff = new \Imagick();
        foreach ([1, 40] as $size) {
            $page = new \Imagick();
            $page->newImage($size, $size, 'white');
            $page->setImageFormat('tiff');
            $tiff->addImage($page);
        }
        $tiff->setFormat('tiff');
        $storage = $this->storage($tiff->getImagesBlob());
        $imageManager = new ImageManager(['driver' => 'imagick']);

        self::assertSame(1, (new StoredImageReader($imageManager, $storage, 100_000))->read('image')->width());
        $this->expectException(NotReadableException::class);
        (new StoredImageReader($imageManager, $storage, 1_000))->read('image');
    }

    public function testAllowedImageIsDecoded(): void
    {
        $storage = $this->storage(self::png(20, 10));

        self::assertSame(20, (new StoredImageReader(new ImageManager(), $storage, 200))->read('image')->width());
        $this->expectException(NotReadableException::class);
        (new StoredImageReader($this->unusedImageManager(), $storage, 199))->read('image');
    }

    public function testSizeIsReadWithoutDecoding(): void
    {
        foreach ([self::pngHeader(50000, 40000) => [50000, 40000], self::gif(1000, 900, 2) => [1000, 900]] as $content => $size) {
            self::assertSame($size, (new StoredImageReader($this->unusedImageManager(), $this->storage($content), 1))->readSize('image'));
        }
        $this->expectException(NotReadableException::class);
        (new StoredImageReader($this->unusedImageManager(), $this->storage('not an image')))->readSize('image');
    }

    /**
     * Handlers log a refused image and end normally: the message is neither retried nor delivered again. The size
     * stored in database, which users can write, does not count.
     */
    public function testHandlersIgnoreARefusedImage(): void
    {
        $storage = $this->storage(self::pngHeader(50000, 40000));
        $imageManager = $this->unusedImageManager();
        $document = (new Document())->setFolder('folder')->setFilename('image.png')->setMimeType('image/png');
        $document->setImageWidth(1)->setImageHeight(1);
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createMock(ObjectManager::class));
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };
        $shared = [$managerRegistry, $logger, $storage];

        (new DocumentAverageColorMessageHandler($imageManager, ...$shared))(new DocumentAverageColorMessage(1));
        (new DocumentRawMessageHandler(
            new DownscaleImageManager($this->createMock(EntityManagerInterface::class), $storage, $imageManager, $logger, 2500),
            ...$shared,
        ))(new DocumentRawMessage(1));
        self::assertSame(['warning', 'warning'], $logger->levels);

        (new DocumentSizeMessageHandler($imageManager, ...$shared))(new DocumentSizeMessage(1));
        self::assertSame([50000, 40000], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testPrivateDocumentIsNeverProcessed(): void
    {
        $document = (new Document())->setFolder('folder')->setFilename('image.png')->setMimeType('image/png');

        self::assertTrue($document->isProcessable());
        $document->setPrivate(true);
        self::assertFalse($document->isProcessable());
    }

    private function unusedImageManager(string $driver = 'gd'): ImageManager
    {
        $imageManager = $this->createMock(ImageManager::class);
        $imageManager->config['driver'] = $driver;
        $imageManager->expects($this->never())->method('make');

        return $imageManager;
    }

    private function storage(string $content): FilesystemOperator
    {
        $storage = $this->createMock(MountManager::class);
        $storage->method('publicUrl')->willReturn('/files/folder/image.png');
        $storage->method('readStream')->willReturnCallback(static function () use ($content) {
            // Handlers lock it.
            $stream = tmpfile();
            \assert(\is_resource($stream));
            fwrite($stream, $content);
            rewind($stream);

            return $stream;
        });

        return $storage;
    }

    /**
     * Header of a JPEG of 3 components, until its first scan.
     *
     * @param int $frame     marker: 0xC0 baseline, 0xC2 progressive
     * @param int $luminance sampling factors of the first component, the others have 0x11
     */
    private static function jpeg(int $width, int $height, int $frame, int $luminance, int $scanComponents = 3): string
    {
        return "\xFF\xD8\xFF\xE0".pack('n', 16)."JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"
            .\chr(0xFF).\chr($frame).pack('nCnnC', 17, 8, $height, $width, 3).pack('C9', 1, $luminance, 0, 2, 0x11, 0, 3, 0x11, 0)
            ."\xFF\xDA".pack('nC', 6 + 2 * $scanComponents, $scanComponents).str_repeat("\x00", 2 * $scanComponents + 3)."\xFF\xD9";
    }

    private static function pngHeader(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNC5', $width, $height, 8, 2, 0, 0, 0).pack('N', 0);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function png(int $width, int $height): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($width, $height));

        return (string) ob_get_clean();
    }

    private static function gif(int $width, int $height, int $frames): string
    {
        // Screen with a color table of two colors, then frames of one pixel.
        return 'GIF89a'.pack('vvC3', $width, $height, 0x80, 0, 0)."\x00\x00\x00\xFF\xFF\xFF"
            .str_repeat("\x21\xF9\x04\x00\x00\x00\x00\x00\x2C".pack('vvvvC', 0, 0, 1, 1, 0)."\x02\x02\x44\x01\x00", $frames).';';
    }
}
