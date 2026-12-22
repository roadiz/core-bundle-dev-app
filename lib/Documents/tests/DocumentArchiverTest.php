<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Documents\DocumentArchiver;
use RZ\Roadiz\Documents\Models\SimpleDocument;

final class DocumentArchiverTest extends TestCase
{
    /**
     * Two archives of the same name made during the same second never share a file.
     */
    public function testArchivesNeverShareAFile(): void
    {
        $paths = [];
        try {
            for ($i = 0; $i < 3; ++$i) {
                $paths[] = $path = $this->archiver()->archive([$this->document('file-'.$i.'.txt')], 'Shared name', false);
                self::assertSame(['file-'.$i.'.txt'], self::entries($path));
            }
            self::assertCount(3, array_unique($paths));
            self::assertSame('0600', substr(\sprintf('%o', fileperms($paths[0])), -4));
        } finally {
            array_map(unlink(...), array_filter(array_unique($paths), is_file(...)));
        }
    }

    public function testServedArchiveIsNamedThenDeleted(): void
    {
        $response = $this->archiver()->archiveAndServe([$this->document('file.txt')], 'Été 2026');
        $path = $response->getFile()->getPathname();

        self::assertFileExists($path);
        self::assertMatchesRegularExpression('/^attachment; filename=Ete_2026_\d{14}\.zip$/', (string) $response->headers->get('Content-Disposition'));
        $this->expectOutputRegex('/^PK/');
        $response->sendContent();
        self::assertFileDoesNotExist($path);
    }

    public function testFailedArchiveIsDeleted(): void
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('read')->willThrowException(new UnableToReadFile());
        $name = uniqid('failed');

        try {
            (new DocumentArchiver($storage))->archiveAndServe([$this->document('file.txt')], $name);
            self::fail('The file cannot be read.');
        } catch (UnableToReadFile) {
            self::assertSame([], glob(sys_get_temp_dir().'/*'.$name.'*'));
        }
    }

    private function archiver(): DocumentArchiver
    {
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('read')->willReturn('content');

        return new DocumentArchiver($storage);
    }

    private function document(string $filename): SimpleDocument
    {
        return (new SimpleDocument())->setFilename($filename)->setFolder('folder')->setMimeType('text/plain');
    }

    /**
     * @return list<string>
     */
    private static function entries(string $path): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $entries;
    }
}
