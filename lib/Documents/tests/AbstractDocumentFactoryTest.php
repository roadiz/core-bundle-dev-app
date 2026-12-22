<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests;

use League\Flysystem\MountManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\DocumentFinderInterface;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SimpleDocument;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AbstractDocumentFactoryTest extends TestCase
{
    private function createFactory(): AbstractDocumentFactory
    {
        return new class($this->createMock(MountManager::class), $this->createMock(DocumentFinderInterface::class), new NullLogger()) extends AbstractDocumentFactory {
            protected function createDocument(): DocumentInterface
            {
                throw new \BadMethodCallException('Not needed for this test.');
            }

            protected function persistDocument(DocumentInterface $document): void
            {
                throw new \BadMethodCallException('Not needed for this test.');
            }
        };
    }

    /**
     * @dataProvider forbiddenFilenameProvider
     */
    public function testForbiddenFilenamesAreRejected(string $filename): void
    {
        $this->assertFalse($this->createFactory()->isFilenameAllowed($filename));
    }

    public function forbiddenFilenameProvider(): array
    {
        return [
            ['evil.php'],
            ['shell.php.jpg'],
            ['.htaccess'],
            ['x.PHP'],
            ['evil.PHP'],
            ['image.svgz'],
            ['feed.rss'],
            ['feed.Atom'],
            ['playlist.xspf'],
            ['style.xsl'],
            ['style.xslt'],
            ['window.xul'],
            ["evil.ph\u{1E57}"],
            ["evil.\u{FF50}\u{FF48}\u{FF50}"],
        ];
    }

    /**
     * @dataProvider allowedFilenameProvider
     */
    public function testAllowedFilenamesArePermitted(string $filename): void
    {
        $this->assertTrue($this->createFactory()->isFilenameAllowed($filename));
    }

    public function allowedFilenameProvider(): array
    {
        return [
            ['photo.jpg'],
            ['report.pdf'],
            ['noext'],
            ['logo.svg'],
            // The base name is not an extension.
            ['rss.svg'],
            ['atom.png'],
            ['data.xml'],
            ['track.gpx'],
            ['map.kml'],
        ];
    }

    public function testGetDocumentRejectsForbiddenFileType(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'roadiz_test_') . '.php';
        file_put_contents($path, '<?php echo "evil"; ?>');

        try {
            $this->expectException(DocumentTypeNotAllowedException::class);
            $this->createFactory()->setFile(new File($path))->getDocument();
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    public function svgProvider(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';

        return [
            ['svg', $svg],
            ["\u{017F}vg", $svg],
            // Recognized by its content, whatever its name and declared type.
            ['png', $svg],
            ['xml', '<?xml version="1.0"?><!-- ' . str_repeat('comment ', 1000) . '-->' . $svg],
            ['bin', "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $svg, 'UTF-16LE', 'UTF-8')],
        ];
    }

    /**
     * @dataProvider svgProvider
     */
    public function testSvgContentIsSanitizedBeforeStorage(string $extension, string $svg): void
    {
        $written = null;
        $storage = $this->storage($written);
        $created = $this->createStorageFactory($storage)->setFile($this->upload('evil.' . $extension, $svg))->getDocument();
        self::assertSanitized($written, $created);

        $written = null;
        $updated = (new SimpleDocument())->setFolder('folder')->setFilename('previous.png')->setMimeType('image/png');
        $this->createStorageFactory($storage)->setFile($this->upload('evil.' . $extension, $svg))->updateDocument($updated);
        self::assertSanitized($written, $updated);
    }

    public function testAnSvgThatCannotBeSanitizedIsRefused(): void
    {
        $written = null;
        $storage = $this->storage($written);
        $svg = '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>';

        try {
            $this->createStorageFactory($storage)->setFile($this->upload('image.png', $svg))->getDocument();
            self::fail('The file cannot be sanitized.');
        } catch (DocumentTypeNotAllowedException) {
        }

        // The previous file of an updated document is kept.
        $storage->method('fileExists')->willReturn(true);
        $storage->expects($this->never())->method('delete');
        $document = (new SimpleDocument())->setFolder('folder')->setFilename('previous.png')->setMimeType('image/png');
        try {
            $this->createStorageFactory($storage)->setFile($this->upload('image.png', $svg))->updateDocument($document);
            self::fail('The file cannot be sanitized.');
        } catch (DocumentTypeNotAllowedException) {
            self::assertSame('previous.png', $document->getFilename());
            self::assertNull($written);
        }
    }

    public function testOtherXmlFilesAreStoredUnchanged(): void
    {
        $written = null;
        $content = '<?xml version="1.0"?><page><svg xmlns="http://www.w3.org/2000/svg"><script/></svg></page>';

        $document = $this->createStorageFactory($this->storage($written))
            ->setFile($this->upload('page.xml', $content, 'text/xml'))
            ->getDocument();

        self::assertSame($content, $written);
        self::assertSame('text/xml', $document?->getMimeType());
    }

    private static function assertSanitized(?string $written, ?DocumentInterface $document): void
    {
        self::assertNotNull($written);
        self::assertStringNotContainsString('script', $written);
        self::assertStringContainsString('svg', $written);
        self::assertStringContainsString('rect', $written);
        self::assertSame('image/svg+xml', $document?->getMimeType());
    }

    private function storage(?string &$written): MountManager&MockObject
    {
        $storage = $this->createMock(MountManager::class);
        $storage->method('writeStream')->willReturnCallback(function (string $path, $stream) use (&$written): void {
            $written = stream_get_contents($stream);
        });

        return $storage;
    }

    private function createStorageFactory(MountManager $storage): AbstractDocumentFactory
    {
        return new class($storage, $this->createMock(DocumentFinderInterface::class), new NullLogger()) extends AbstractDocumentFactory {
            protected function createDocument(): DocumentInterface
            {
                return (new SimpleDocument())->setFolder('folder');
            }

            protected function persistDocument(DocumentInterface $document): void
            {
            }
        };
    }

    private function upload(string $name, string $content, string $mimeType = 'image/png'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'roadiz_test_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $mimeType, test: true);
    }
}
