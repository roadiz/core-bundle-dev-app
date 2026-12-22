<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Intervention\Image\Exception\NotReadableException;
use Intervention\Image\ImageManager;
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
use RZ\Roadiz\Documents\ImageHeader;

/**
 * The dimensions of a stored image are read from its header, and it is not decoded when they are too large or
 * unknown. Large images are crafted headers, without image data.
 */
final class ImageHeaderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedProvider(): iterable
    {
        yield 'over the limit' => [self::pngHeader(8001, 8000)];
        yield 'one very long side' => [self::pngHeader(64_000_001, 1)];
        yield 'not an image' => ['not an image'];
        yield 'empty file' => [''];
        yield 'unknown dimensions' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00"];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testImageIsNotDecodable(string $content): void
    {
        $this->expectException(NotReadableException::class);
        ImageHeader::assertDecodable(self::stream($content));
    }

    public function testAllowedImageIsDecoded(): void
    {
        ImageHeader::assertDecodable(self::stream(self::pngHeader(8000, 8000)));

        ob_start();
        imagepng(imagecreatetruecolor(20, 10));
        $image = (new ImageManager())->make(ImageHeader::assertDecodable(self::stream((string) ob_get_clean())));
        self::assertSame([20, 10], [$image->width(), $image->height()]);
    }

    /**
     * Handlers log a refused image and end normally: the message is neither retried nor delivered again. The size
     * stored in database, which users can write, does not count.
     */
    public function testHandlersNeverDecodeATooLargeImage(): void
    {
        $storage = $this->createMock(MountManager::class);
        $storage->method('publicUrl')->willReturn('/files/folder/image.png');
        $storage->method('readStream')->willReturnCallback(
            static fn () => self::stream(self::pngHeader(50000, 40000))
        );
        $imageManager = $this->createMock(ImageManager::class);
        $imageManager->expects($this->never())->method('make');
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
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $downscaler = new DownscaleImageManager($entityManager, $storage, $imageManager, $logger, 2500);
        $shared = [$managerRegistry, $logger, $storage];

        (new DocumentAverageColorMessageHandler(...[...$shared, $imageManager]))(new DocumentAverageColorMessage(1));
        (new DocumentRawMessageHandler($downscaler, ...$shared))(new DocumentRawMessage(1));
        self::assertSame(['warning', 'warning'], $logger->levels);

        (new DocumentSizeMessageHandler(...[...$shared, $imageManager]))(new DocumentSizeMessage(1));
        self::assertSame([50000, 40000], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testPrivateDocumentIsNeverProcessed(): void
    {
        $document = (new Document())->setFolder('folder')->setFilename('image.png')->setMimeType('image/png');

        self::assertTrue($document->isProcessable());
        $document->setPrivate(true);
        self::assertFalse($document->isProcessable());
    }

    /**
     * @return resource
     */
    private static function stream(string $content)
    {
        // Handlers lock it.
        $stream = tmpfile();
        \assert(\is_resource($stream));
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    private static function pngHeader(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNC5', $width, $height, 8, 2, 0, 0, 0) . pack('N', 0);
    }
}
