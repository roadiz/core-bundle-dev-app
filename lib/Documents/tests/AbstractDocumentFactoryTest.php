<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests;

use League\Flysystem\MountManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\DocumentFinderInterface;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\FolderInterface;
use RZ\Roadiz\Documents\Models\SimpleDocument;
use Symfony\Bridge\PhpUnit\ExpectDeprecationTrait;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AbstractDocumentFactoryTest extends TestCase
{
    use ExpectDeprecationTrait;

    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }
        $this->tempFiles = [];
    }

    private function createFactory(?MountManager $storage = null): AbstractDocumentFactory
    {
        return new class($storage ?? $this->createMock(MountManager::class), $this->createMock(DocumentFinderInterface::class), new NullLogger()) extends AbstractDocumentFactory {
            /** @var DocumentInterface[] */
            public array $persisted = [];

            protected function createDocument(): DocumentInterface
            {
                return new SimpleDocument();
            }

            protected function persistDocument(DocumentInterface $document): void
            {
                $this->persisted[] = $document;
            }
        };
    }

    private function createTempFile(string $extension = 'txt'): File
    {
        $path = sys_get_temp_dir().'/'.uniqid('roadiz_test_', true).'.'.$extension;
        file_put_contents($path, uniqid('content', true));
        $this->tempFiles[] = $path;

        return new File($path);
    }

    private function createFolder(): FolderInterface
    {
        $folder = $this->createMock(FolderInterface::class);
        $folder->method('addDocument')->willReturnSelf();

        return $folder;
    }

    public function testCreateFromFileDoesNotInheritPreviousFolder(): void
    {
        $factory = $this->createFactory();
        $folder = $this->createFolder();

        $first = $factory->createFromFile($this->createTempFile(), $folder);
        $second = $factory->createFromFile($this->createTempFile());

        $this->assertInstanceOf(SimpleDocument::class, $first);
        $this->assertSame([$folder], $first->getFolders()->toArray());
        $this->assertInstanceOf(SimpleDocument::class, $second);
        $this->assertCount(0, $second->getFolders());
    }

    public function testCreateEmptyPersistsDocumentWithoutFile(): void
    {
        $factory = $this->createFactory();

        $document = $factory->createEmpty();

        $this->assertSame('', $document->getFilename());
        $this->assertSame([$document], $factory->persisted);
    }

    public function testReplaceFileUpdatesDocumentFromGivenFile(): void
    {
        $storage = $this->createMock(MountManager::class);
        $storage->expects($this->once())->method('writeStream');
        $document = (new SimpleDocument())->setFilename('old.txt')->setMimeType('text/plain');
        $file = $this->createTempFile('csv');

        $result = $this->createFactory($storage)->replaceFile($document, $file);

        $this->assertSame($document, $result);
        $this->assertSame($file->getFilename(), $document->getFilename());
    }

    /**
     * @group legacy
     */
    public function testLegacyStatefulPathStillWorks(): void
    {
        $this->expectDeprecation('Since roadiz/documents 2.7.62: Method "RZ\Roadiz\Documents\AbstractDocumentFactory::setFolder()" is deprecated, pass the folder to "createFromFile()" instead.');
        $this->expectDeprecation('Since roadiz/documents 2.7.62: Method "RZ\Roadiz\Documents\AbstractDocumentFactory::setFile()" is deprecated, pass the file to "createFromFile()" or "replaceFile()" instead.');
        $this->expectDeprecation('Since roadiz/documents 2.7.62: Method "RZ\Roadiz\Documents\AbstractDocumentFactory::getDocument()" is deprecated, use "createFromFile()" or "createEmpty()" instead.');

        $folder = $this->createFolder();
        $document = $this->createFactory()->setFolder($folder)->setFile($this->createTempFile())->getDocument();

        $this->assertInstanceOf(SimpleDocument::class, $document);
        $this->assertSame([$folder], $document->getFolders()->toArray());
    }

    /**
     * @group legacy
     */
    public function testResetClearsLegacyState(): void
    {
        $factory = $this->createFactory();
        $factory->setFolder($this->createFolder())->setFile($this->createTempFile());

        $factory->reset();

        $this->assertNull($factory->getFolder());
        $this->expectException(\BadMethodCallException::class);
        $factory->getFile();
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
            ['rss.svg'],
            ['atom.min.png'],
            ['data.xml'],
            ['track.gpx'],
            ['map.kml'],
        ];
    }

    public function testGetDocumentRejectsForbiddenFileType(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'roadiz_test_').'.php';
        file_put_contents($path, '<?php echo "evil"; ?>');

        try {
            $this->expectException(DocumentTypeNotAllowedException::class);
            $this->createFactory()->createFromFile(new File($path));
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
            ['xml', '<?xml version="1.0"?><!-- '.str_repeat('comment ', 1000).'-->'.$svg],
            ['bin', "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>'.$svg, 'UTF-16LE', 'UTF-8')],
        ];
    }

    /**
     * @dataProvider svgProvider
     */
    public function testGetDocumentSanitizesSvgContentBeforeStorage(string $extension, string $svg): void
    {
        $tempnam = (string) tempnam(sys_get_temp_dir(), 'roadiz_test_');
        $path = $tempnam.'.'.$extension;
        file_put_contents($path, $svg);

        $storage = $this->createMock(MountManager::class);
        $written = null;
        $storage->method('writeStream')->willReturnCallback(
            function (string $path, $stream) use (&$written): void {
                $written = stream_get_contents($stream);
            }
        );

        $document = $this->createMock(DocumentInterface::class);
        $document->method('getMountPath')->willReturn('documents/evil.svg');

        $factory = new class($storage, $this->createMock(DocumentFinderInterface::class), new NullLogger(), $document) extends AbstractDocumentFactory {
            public function __construct(
                MountManager $storage,
                DocumentFinderInterface $finder,
                NullLogger $logger,
                private readonly DocumentInterface $doc,
            ) {
                parent::__construct($storage, $finder, $logger);
            }

            protected function createDocument(): DocumentInterface
            {
                return $this->doc;
            }

            protected function persistDocument(DocumentInterface $document): void
            {
            }
        };

        try {
            $factory->createFromFile(new UploadedFile($path, 'evil.'.$extension, 'image/png', test: true));
        } finally {
            foreach ([$path, $tempnam] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }

        $this->assertNotNull($written);
        $this->assertStringNotContainsString('script', $written);
        $this->assertStringContainsString('svg', $written);
        $this->assertStringContainsString('rect', $written);
    }

    public function testAnSvgThatCannotBeSanitizedIsRefused(): void
    {
        $file = $this->createTempFile();
        file_put_contents($file->getPathname(), '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>');
        $storage = $this->createMock(MountManager::class);
        $storage->expects($this->never())->method('writeStream');

        $this->expectException(DocumentTypeNotAllowedException::class);
        $this->createFactory($storage)->createFromFile($file);
    }

    public function testAReplacedDocumentIsUnchangedWhenItsNewSvgIsRefused(): void
    {
        $file = $this->createTempFile('svg');
        file_put_contents($file->getPathname(), '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>');
        $document = (new SimpleDocument())->setFolder('folder')->setFilename('previous.png')->setMimeType('image/png');

        try {
            $this->createFactory()->replaceFile($document, $file);
            self::fail('The file cannot be sanitized.');
        } catch (DocumentTypeNotAllowedException) {
            self::assertSame(['folder', 'previous.png', 'image/png'], [$document->getFolder(), $document->getFilename(), $document->getMimeType()]);
        }
    }

    public function testOtherXmlFilesAreStoredUnchanged(): void
    {
        $file = $this->createTempFile('xml');
        $content = '<?xml version="1.0"?><page><svg xmlns="http://www.w3.org/2000/svg"><script/></svg></page>';
        file_put_contents($file->getPathname(), $content);
        $written = null;
        $storage = $this->createMock(MountManager::class);
        $storage->method('writeStream')->willReturnCallback(function (string $path, $stream) use (&$written): void {
            $written = stream_get_contents($stream);
        });

        $document = $this->createFactory($storage)->createFromFile(
            new UploadedFile($file->getPathname(), 'page.xml', 'text/xml', test: true)
        );

        $this->assertSame($content, $written);
        $this->assertSame('text/xml', $document?->getMimeType());
    }
}
