<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use League\Flysystem\MountManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\DocumentFinderInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Replacing a document file must not keep metadata derived from the previous file.
 */
final class DocumentFactoryUpdateDocumentTest extends TestCase
{
    // 2×3 px PNG
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAEElEQVR4nGP4z8AARAwoFABE0AX7pM/egAAAAABJRU5ErkJggg==';

    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/rz_update_document_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testReplacingAnImageReadsTheHeaderSizeAndResetsDerivedMetadata(): void
    {
        $path = $this->dir.'/new.png';
        file_put_contents($path, base64_decode(self::PNG));
        $hash = hash_file('sha256', $path);

        $document = $this->updateDocument($path);

        $this->assertSame(2, $document->getImageWidth());
        $this->assertSame(3, $document->getImageHeight());
        $this->assertSame(0, $document->getMediaDuration());
        $this->assertNull($document->getImageAverageColor());
        $this->assertSame($hash, $document->getFileHash());
        $this->assertSame('sha256', $document->getFileHashAlgorithm());
    }

    public function testReplacingWithANonRasterFileResetsSizeForHandlers(): void
    {
        $path = $this->dir.'/new.pdf';
        file_put_contents($path, '%PDF-1.4 not an image');

        $document = $this->updateDocument($path);

        // 0 lets DocumentSizeMessageHandler, DocumentSvgMessageHandler or DocumentAudioVideoMessageHandler resolve it.
        $this->assertSame(0, $document->getImageWidth());
        $this->assertSame(0, $document->getImageHeight());
        $this->assertSame(0, $document->getMediaDuration());
    }

    public function testReplacingWithAnSvgHashesTheFileBeforeSanitization(): void
    {
        $path = $this->dir.'/new.svg';
        $dirtySvg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';
        file_put_contents($path, $dirtySvg);

        $document = $this->updateDocument($path);

        // Like getDocument(): duplicate detection looks up the hash of the uploaded file.
        $this->assertSame(hash('sha256', $dirtySvg), $document->getFileHash());
    }

    public function testReplacingAFileRemovesTheRawDocumentOfThePreviousFile(): void
    {
        $path = $this->dir.'/new.png';
        file_put_contents($path, base64_decode(self::PNG));
        $rawDocument = new Document();
        $rawDocument->setRaw(true);

        $manager = $this->createMock(ObjectManager::class);
        $manager->expects($this->once())->method('remove')->with($this->identicalTo($rawDocument));
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        // Small enough not to be downscaled: DocumentRawMessageHandler will not replace the raw document.
        $document = $this->updateDocument($path, $registry, $rawDocument);

        $this->assertNull($document->getRawDocument());
    }

    /**
     * @return iterable<string, array{string, string, array{int, int}}>
     */
    public static function headerSizeProvider(): iterable
    {
        // All images are 2×3 px.
        yield 'animated gif: header size' => ['new.gif', 'R0lGODlhAgADAIEAAAAAAAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQABQAAACwAAAAAAgADAAAIBgABCBwYEAAh+QQBBQABACwAAAAAAgADAIFQAAAAAAAAAAAAAAAIBgABCBwYEAAh+QQBBQABACwAAAAAAgADAIGgAAAAAAAAAAAAAAAIBgABCBwYEAA7', [2, 3]];
        yield 'jpeg without exif (canvas export)' => ['new.jpg', '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/2wBDARESEhgVGC8aGi9jQjhCY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2P/wAARCAADAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDFoooryz7w/9k=', [2, 3]];
        // Auto-oriented by the image driver: uncertain without reading the orientation.
        yield 'png with an eXIf chunk' => ['new.png', 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAGmVYSWZNTQAqAAAACAABARIAAwAAAAEABgAAAAAAANZnS2kAAAATSURBVHicY/zPwMDAwMDEgEwBABRAAQXdI3kOAAAAAElFTkSuQmCC', [0, 0]];
        yield 'png with an orNT chunk' => ['new.png', 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAAW9yTlQGUcbiOQAAABBJREFUeJxj+M/AAEQMKBQARNAF+6TP3oAAAAAASUVORK5CYII=', [0, 0]];
        yield 'png with a raw exif profile' => ['new.png', 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAMnRFWHRSYXcgcHJvZmlsZSB0eXBlIGV4aWYACmV4aWYKICAxMAo0NTc4Njk2NjAwMDA0ZDRkCiAE3JUAAAAQSURBVHicY/jPwABEDCgUAETQBfukz96AAAAAAElFTkSuQmCC', [0, 0]];
        yield 'png without orientation' => ['new.png', self::PNG, [2, 3]];
    }

    /**
     * @dataProvider headerSizeProvider
     *
     * @param array{int, int} $expected
     */
    public function testReplacingAnImageReadsItsHeaderOnly(string $filename, string $base64, array $expected): void
    {
        $this->assertSame($expected, $this->sizeAfterReplacing($filename, base64_decode($base64)));
    }

    public function testReplacingWithAnOrientedJpegSwapsItsSizeOrLetsTheHandlerDoIt(): void
    {
        // 2×3 px JPEG stored with EXIF orientation 6 (displayed rotated, as 3×2)
        $size = $this->sizeAfterReplacing('rotated.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/4QAiRXhpZgAATU0AKgAAAAgAAQESAAMAAAABAAYAAAAAAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/2wBDARESEhgVGC8aGi9jQjhCY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2P/wAARCAADAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDFoooryz7w/9k='));

        // Without the exif extension, DocumentSizeMessageHandler computes it with the configured driver.
        $this->assertSame(\function_exists('exif_read_data') ? [3, 2] : [0, 0], $size);
    }

    public function testReplacingAnImageBeyondTheDownscaleSizeLetsTheHandlerDoIt(): void
    {
        // 3 px high > 2: DocumentRawMessageHandler will downscale it, changing its size.
        $this->assertSame([0, 0], $this->sizeAfterReplacing('new.png', base64_decode(self::PNG), 2));
        $this->assertSame([2, 3], $this->sizeAfterReplacing('new.png', base64_decode(self::PNG), 3));
    }

    public function testReplacingWithAnInvalidUploadDoesNothing(): void
    {
        $document = new Document();
        $document->setFolder('abcdef');
        $document->setFilename('old.png');
        $document->setImageWidth(800);

        $this->createFactory()->setFile(new UploadedFile('', 'new.png', null, UPLOAD_ERR_NO_FILE))->updateDocument($document);

        $this->assertSame('old.png', $document->getFilename());
        $this->assertSame(800, $document->getImageWidth());
    }

    /**
     * @return array{int, int}
     */
    private function sizeAfterReplacing(string $filename, string $content, int $maxPixelSize = 0): array
    {
        $path = $this->dir.'/'.$filename;
        file_put_contents($path, $content);
        $document = new Document();
        $document->setFolder('abcdef');
        $document->setFilename('old.png');
        $document->setImageWidth(800);
        $document->setImageHeight(600);

        $this->createFactory($maxPixelSize)->setFile(new File($path))->updateDocument($document);

        return [$document->getImageWidth(), $document->getImageHeight()];
    }

    private function createFactory(int $maxPixelSize = 0): DocumentFactory
    {
        $storage = $this->createMock(MountManager::class);
        // Nothing is decoded during the request: the stored file is never read back.
        $storage->expects($this->never())->method('readStream');

        return new DocumentFactory(
            $this->createMock(ManagerRegistry::class),
            $storage,
            $this->createMock(DocumentFinderInterface::class),
            new NullLogger(),
            $maxPixelSize,
        );
    }

    private function updateDocument(string $newFilePath, ?ManagerRegistry $registry = null, ?Document $rawDocument = null): Document
    {
        $document = new Document();
        $document->setRawDocument($rawDocument);
        $document->setFolder('abcdef');
        $document->setFilename('old.jpg');
        $document->setMimeType('image/jpeg');
        $document->setImageWidth(800);
        $document->setImageHeight(600);
        $document->setMediaDuration(12);
        $document->setImageAverageColor('#ff0000');
        $document->setFileHash(str_repeat('0', 64));
        $document->setFileHashAlgorithm('sha256');

        $factory = new DocumentFactory(
            $registry ?? $this->createMock(ManagerRegistry::class),
            $this->createMock(MountManager::class),
            $this->createMock(DocumentFinderInterface::class),
            new NullLogger(),
        );
        $factory->setFile(new File($newFilePath))->updateDocument($document);

        return $document;
    }
}
