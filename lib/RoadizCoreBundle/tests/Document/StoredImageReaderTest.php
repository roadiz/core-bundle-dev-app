<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\ImageInterface;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\DocumentSizeReader;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAverageColorMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentRawMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentAverageColorMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentRawMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSizeMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\Console\DocumentSizeCommand;
use RZ\Roadiz\Documents\DownscaleImageManager;
use RZ\Roadiz\Documents\StoredImageReader;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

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
        yield 'GIF over the limit with all its frames' => [self::gif(1000, 1000, [[1, 1], [1, 1]])];
        yield 'GIF frame larger than its canvas' => [self::gif(1, 1, [[2000, 2000]])];
        yield 'GIF of many small frames' => [self::gif(1, 1, array_fill(0, 200, [1, 1]))];
        yield 'GIF with bytes between its frames' => [self::gif(1000, 1000, [[1, 1], [1, 1]], "\x00\x01")];
        yield 'animated WebP over the limit' => [self::webp(800, 800, 2)];
        // 600 000 pixels, and the coefficients of 3 full samples per pixel: 2.5 times the memory.
        yield 'progressive JPEG over the limit with its coefficients' => [self::jpeg(1000, 600, 0xC2, 0x11)];
        yield 'JPEG in several scans' => [self::jpeg(1000, 600, 0xC0, 0x11, scanComponents: 1)];
        yield 'not an image' => ['not an image'];
        yield 'empty file' => [''];
        // Its only dimensions are in a comment.
        yield 'unknown dimensions' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00"];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testImageIsRefusedBeforeDecoding(string $content): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('config')->willReturn(new Config());
        $driver->expects($this->never())->method('handleInput');

        $this->expectException(DecoderException::class);
        (new StoredImageReader(new ImageManager($driver), $this->storage($content), 1_000_000))->read('image');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedJpegProvider(): iterable
    {
        yield 'baseline' => [self::jpeg(1000, 600, 0xC0, 0x11)];
        // Subsampled colors: 1.75 times the memory.
        yield 'progressive with subsampled colors' => [self::jpeg(1000, 571, 0xC2, 0x22)];
    }

    /**
     * @dataProvider allowedJpegProvider
     */
    public function testJpegUnderTheLimitIsDecoded(string $content): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('config')->willReturn(new Config());
        $driver->expects($this->once())->method('handleInput')->willReturn($this->createMock(ImageInterface::class));

        (new StoredImageReader(new ImageManager($driver), $this->storage($content), 1_000_000))->read('image');
    }

    public function testRefusedImageKeepsTheSizeOfItsHeader(): void
    {
        $storage = $this->storage(self::jpeg(3000, 600, 0xC2, 0x11));
        $document = (new Document())->setFolder('folder')->setFilename('image.jpg')->setMimeType('image/jpeg');
        $reader = new StoredImageReader(new ImageManager(GdDriver::class), $storage, 2_000_000);

        // Over the max pixel size (2500), but never downscaled.
        (new DocumentSizeReader($reader, $storage, new NullLogger(), 2500))->read($document);

        self::assertSame([3000, 600], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    /**
     * As Intervention does with GD, the image is only rotated when its EXIF data can be read.
     */
    public function testTooLargeJpegKeepsItsOrientation(): void
    {
        $storage = $this->storage(self::rotatedJpeg(3000, 600));
        $size = \function_exists('exif_read_data') ? [600, 3000] : [3000, 600];

        self::assertSame($size, (new StoredImageReader(new ImageManager(GdDriver::class), $storage, 2_000_000))->readSize('image'));
        self::assertSame([3000, 600], (new StoredImageReader(new ImageManager(GdDriver::class, autoOrientation: false), $storage, 2_000_000))->readSize('image'));
    }

    public function testSizeCommandReadsTheHeaderOfATooLargeJpeg(): void
    {
        $storage = $this->storage(self::jpeg(3000, 600, 0xC2, 0x11));
        $imageManager = new ImageManager(GdDriver::class);
        $document = (new Document())->setFolder('folder')->setFilename('image.jpg')->setMimeType('image/jpeg');

        $this->runSizeCommand($document, $imageManager, $storage, new StoredImageReader($imageManager, $storage, 2_000_000));

        self::assertSame([3000, 600], [$document->getImageWidth(), $document->getImageHeight()]);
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

        self::assertSame(1, (new StoredImageReader(new ImageManager(ImagickDriver::class), $storage, 100_000))->read('image')->width());
        $this->expectException(DecoderException::class);
        (new StoredImageReader(new ImageManager(ImagickDriver::class), $storage, 1_000))->read('image');
    }

    public function testAllowedImageIsDecoded(): void
    {
        $reader = new StoredImageReader(new ImageManager(GdDriver::class), $this->storage(self::png(20, 10)), 200);

        self::assertSame(20, $reader->read('image')->width());
        $this->expectException(DecoderException::class);
        $reader->read('image', 199);
    }

    /**
     * Animations often have many pixels, but their size is certain: neither the pixel limit nor the max pixel size apply.
     */
    public function testSizeOfAnAnimationIsReadFromItsHeader(): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('config')->willReturn(new Config());
        $driver->expects($this->never())->method('handleInput');
        $imageManager = new ImageManager($driver);

        foreach (['image/gif' => self::gif(1000, 900, [[1, 1], [1, 1]]), 'image/webp' => self::webp(1000, 900, 3)] as $mimeType => $content) {
            $storage = $this->storage($content);
            $reader = new StoredImageReader($imageManager, $storage, 1_000_000);
            self::assertSame([1000, 900], $reader->readSize('image'));

            $document = (new Document())->setFolder('folder')->setFilename('image')->setMimeType($mimeType);
            (new DocumentSizeReader($reader, $storage, new NullLogger(), 500))->read($document);
            self::assertSame([1000, 900], [$document->getImageWidth(), $document->getImageHeight()]);

            $document->setImageWidth(0)->setImageHeight(0);
            $this->runSizeCommand($document, $imageManager, $storage, $reader);
            self::assertSame([1000, 900], [$document->getImageWidth(), $document->getImageHeight()]);
        }

        $this->expectException(DecoderException::class);
        (new StoredImageReader($imageManager, $this->storage(self::pngHeader(1001, 1000)), 1_000_000))->readSize('image');
    }

    public function testSizeThatCannotBeStoredIsRefused(): void
    {
        $reader = new StoredImageReader(new ImageManager(GdDriver::class), $this->storage(self::gif(32768, 1, [[1, 1]])), 1_000_000);

        $this->expectException(DecoderException::class);
        $this->expectExceptionMessage('32768 x 1');
        $reader->readSize('image');
    }

    private function runSizeCommand(Document $document, ImageManager $imageManager, FilesystemOperator $storage, StoredImageReader $reader): void
    {
        $command = new DocumentSizeCommand($this->createMock(ManagerRegistry::class), $imageManager, $storage, $reader);
        (new \ReflectionMethod($command, 'updateDocumentSize'))->invoke($command, $document);
    }

    /**
     * Handlers log a refused image and end normally: the message is neither retried nor delivered again. The size
     * stored in database, which users can write, does not count.
     */
    public function testHandlersIgnoreARefusedImage(): void
    {
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('config')->willReturn(new Config());
        $driver->expects($this->never())->method('handleInput');
        $storage = $this->storage(self::pngHeader(50000, 50000));
        $reader = new StoredImageReader(new ImageManager($driver), $storage);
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
        $shared = [new LockFactory(new InMemoryStore()), $managerRegistry, $logger, $storage];

        (new DocumentSizeMessageHandler(new DocumentSizeReader($reader, $storage, $logger, 2500), ...$shared))(new DocumentSizeMessage(1));
        (new DocumentAverageColorMessageHandler($reader, ...$shared))(new DocumentAverageColorMessage(1));
        (new DocumentRawMessageHandler(
            new DownscaleImageManager($this->createMock(EntityManagerInterface::class), $storage, $reader, $logger, 2500),
            ...$shared,
        ))(new DocumentRawMessage(1));

        self::assertSame(['warning', 'warning', 'warning'], $logger->levels);
    }

    private function storage(string $content): FilesystemOperator
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('readStream')->willReturnCallback(static function () use ($content) {
            $stream = fopen('php://memory', 'r+');
            \assert(\is_resource($stream));
            fwrite($stream, $content);
            rewind($stream);

            return $stream;
        });

        return $storage;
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

    /**
     * @param list<array{int, int}> $frames
     */
    private static function gif(int $width, int $height, array $frames, string $separator = ''): string
    {
        // Screen with a color table of two colors.
        $gif = 'GIF89a'.pack('vvC3', $width, $height, 0x80, 0, 0)."\x00\x00\x00\xFF\xFF\xFF";
        foreach ($frames as [$frameWidth, $frameHeight]) {
            $gif .= $separator."\x21\xF9\x04\x00\x00\x00\x00\x00\x2C".pack('vvvvC', 0, 0, $frameWidth, $frameHeight, 0)."\x02\x02\x44\x01\x00";
        }

        return $gif.';';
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

    /**
     * Too large JPEG whose EXIF orientation is a quarter turn.
     */
    private static function rotatedJpeg(int $width, int $height): string
    {
        $jpeg = self::jpeg($width, $height, 0xC2, 0x11);
        // Big-endian TIFF header, then an IFD0 with one entry: orientation 6.
        $exif = "Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', 2 + \strlen($exif)).$exif.substr($jpeg, 2);
    }

    private static function webp(int $width, int $height, int $frames): string
    {
        $size = static fn (int $value): string => substr(pack('V', $value - 1), 0, 3);
        $body = 'WEBPVP8X'.pack('V', 10)."\x02\x00\x00\x00".$size($width).$size($height)
            .str_repeat('ANMF'.pack('V', 0), $frames);

        return 'RIFF'.pack('V', \strlen($body)).$body;
    }
}
