<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\EventSubscriber\DocumentStorageSubscriber;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\File;

/**
 * A document file follows its database row: moved files are copied, and their previous location is deleted only
 * once the change is committed. A rolled back change never loses the stored file, and a private document never
 * keeps a public file.
 */
final class DocumentStorageTransactionTest extends KernelTestCase
{
    /** @var list<string> */
    private array $folders = [];
    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->resetManager();
        foreach ($this->documents as $id) {
            $document = $this->em()->find(Document::class, $id);
            if (null !== $document) {
                $this->folders[] = $document->getFolder();
                $this->em()->remove($document);
                $this->em()->flush();
            }
        }
        foreach ($this->folders as $folder) {
            foreach (['public://', 'private://'] as $mount) {
                if ($this->storage()->directoryExists($mount.$folder)) {
                    $this->storage()->deleteDirectory($mount.$folder);
                }
            }
        }

        parent::tearDown();
    }

    public function testRolledBackRenameKeepsTheFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->failAfterFlush(fn () => $document->setFilename('renamed.txt'));

        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/renamed.txt'));
        self::assertSame('original.txt', $this->reload($document)->getFilename());
    }

    public function testRolledBackPrivacyChangeRestoresThePublicFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->failAfterFlush(function () use ($document, $folder): void {
            $document->setPrivate(true);
            $this->em()->flush();
            self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'), 'Deleted during the flush.');
        });

        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->fileExists('private://'.$folder.'/original.txt'));
        self::assertFalse($this->reload($document)->isPrivate());
    }

    public function testFailingToDeleteThePublicFileFailsTheFlush(): void
    {
        $this->failToDelete('public://');
        $document = $this->createDocument();
        $folder = $document->getFolder();

        try {
            $this->runner()->run(function () use ($document): void {
                $document->setPrivate(true);
                $this->em()->flush();
            });
            self::fail('The flush must fail.');
        } catch (UnableToDeleteFile) {
        }
        $this->resetManager();

        self::assertFalse($this->reload($document)->isPrivate());
        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->fileExists('private://'.$folder.'/original.txt'));
    }

    public function testPrivacyRoundTripsLeaveNoPublicFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->runner()->run(function () use ($document): void {
            foreach ([true, false, true] as $private) {
                $document->setPrivate($private);
                $this->em()->flush();
            }
        });
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertSame('plain text', $this->storage()->read('private://'.$folder.'/original.txt'));

        foreach ([false, true] as $private) {
            $document->setPrivate($private);
            $this->em()->flush();
        }
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertSame('plain text', $this->storage()->read('private://'.$folder.'/original.txt'));
    }

    public function testReplacementMadePrivateKeepsNoPublicFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();
        $replace = function (Document $document): void {
            $document->setPrivate(true);
            $this->factory()->replaceFile($document, $this->temporaryFile('new content'));
            $this->folders[] = $document->getFolder();
        };

        $this->failAfterFlush(fn () => $replace($document));
        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->directoryExists('private://'.$folder), 'The private copy is deleted.');
        self::assertFalse($this->storage()->directoryExists('private://'.end($this->folders)), 'The new file is deleted.');

        $document = $this->reload($document);
        $this->runner()->run(function () use ($replace, $document): void {
            $replace($document);
            $this->em()->flush();
        });
        self::assertFalse($this->storage()->directoryExists('public://'.$folder));
        self::assertFalse($this->storage()->directoryExists('private://'.$folder));
        self::assertSame('new content', $this->storage()->read((string) $document->getMountPath()));
    }

    public function testCommittedRenameDeletesThePreviousFileAfterTheCommit(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->runner()->run(function () use ($document, $folder): void {
            $document->setFilename('renamed.txt');
            $this->em()->flush();
            self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'), 'Kept until the commit.');
            self::assertTrue($this->storage()->fileExists('public://'.$folder.'/renamed.txt'));
        });

        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/renamed.txt'));
    }

    public function testRenameAndPrivacyChangeInOneFlush(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $document->setFilename('renamed.txt');
        $document->setPrivate(true);
        $this->em()->flush();

        self::assertSame('plain text', $this->storage()->read('private://'.$folder.'/renamed.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->directoryExists('public://'.$folder));
    }

    public function testPrivacyChangedBackInOneRunKeepsTheFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->runner()->run(function () use ($document): void {
            $document->setPrivate(true);
            $this->em()->flush();
            $document->setPrivate(false);
            $this->em()->flush();
        });

        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/original.txt'));
    }

    public function testRolledBackReplacementKeepsThePreviousFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->failAfterFlush(function () use ($document): void {
            $this->factory()->replaceFile($document, $this->temporaryFile('new content'));
            $this->folders[] = $document->getFolder();
        });

        self::assertSame('plain text', $this->storage()->read('public://'.$folder.'/original.txt'));
        $newFolder = end($this->folders);
        self::assertNotSame($folder, $newFolder);
        self::assertFalse($this->storage()->directoryExists('public://'.$newFolder), 'The new file is deleted.');
        self::assertSame($folder, $this->reload($document)->getFolder());
    }

    public function testCommittedReplacementStoresTheFileInANewFolder(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->runner()->run(function () use ($document, $folder): void {
            $this->factory()->replaceFile($document, $this->temporaryFile('new content'));
            $this->em()->flush();
            self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'), 'Kept until the commit.');
        });

        self::assertNotSame($folder, $document->getFolder());
        self::assertSame('new content', $this->storage()->read((string) $document->getMountPath()));
        self::assertFalse($this->storage()->directoryExists('public://'.$folder));
    }

    public function testRolledBackRemovalKeepsTheFile(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->failAfterFlush(fn () => $this->em()->remove($document));

        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertNotNull($this->em()->find(Document::class, $this->documents[0]));
    }

    public function testCommittedRemovalDeletesTheFileAfterTheCommit(): void
    {
        $document = $this->createDocument();
        $folder = $document->getFolder();

        $this->runner()->run(function () use ($document, $folder): void {
            $this->em()->remove($document);
            $this->em()->flush();
            self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'), 'Kept until the commit.');
        });

        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->directoryExists('public://'.$folder));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function privacyProvider(): iterable
    {
        yield 'made private' => [true];
        yield 'made public' => [false];
    }

    /**
     * replaceFile() writes the new file under the current visibility, before the privacy changes.
     *
     * @dataProvider privacyProvider
     */
    public function testPrivacyChangedAfterReplacementServesTheNewFile(bool $private): void
    {
        $document = $this->createDocument(!$private);
        $oldPath = (string) $document->getMountPath();
        $replace = function (Document $document) use ($private): void {
            $this->factory()->replaceFile($document, $this->temporaryFile('new content'));
            $this->folders[] = $document->getFolder();
            $document->setPrivate($private);
        };

        $this->failAfterFlush(fn () => $replace($document));
        $newFolder = (string) end($this->folders);
        self::assertSame('plain text', $this->storage()->read($oldPath));
        self::assertFalse($this->storage()->directoryExists('public://'.$newFolder), 'The new file is deleted.');
        self::assertFalse($this->storage()->directoryExists('private://'.$newFolder), 'The new file is deleted.');

        $document = $this->reload($document);
        $this->runner()->run(function () use ($replace, $document): void {
            $replace($document);
            $this->em()->flush();
        });
        $newFolder = $document->getFolder();
        self::assertSame('new content', $this->storage()->read((string) $document->getMountPath()));
        self::assertFalse($this->storage()->fileExists($oldPath));
        $other = $private ? 'public://' : 'private://';
        self::assertFalse($this->storage()->directoryExists($other.$newFolder), 'No copy under the other visibility.');
        if ($private) {
            self::assertFalse($this->storage()->directoryExists('public://'.$this->reload($document)->getFolder()));
        }
    }

    private function failAfterFlush(\Closure $change): void
    {
        try {
            $this->runner()->run(function () use ($change): void {
                $change();
                $this->em()->flush();
                throw new \RuntimeException('Operation failed after the flush');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Operation failed after the flush', $exception->getMessage());
        }
        $this->resetManager();
    }

    /**
     * Makes the document storage listener fail to delete files under $prefix.
     */
    private function failToDelete(string $prefix): void
    {
        $storage = $this->storage();
        $failing = $this->createMock(FilesystemOperator::class);
        foreach (['fileExists', 'directoryExists', 'copy', 'setVisibility', 'listContents', 'deleteDirectory'] as $method) {
            $failing->method($method)->willReturnCallback(fn (mixed ...$arguments) => $storage->$method(...$arguments));
        }
        $failing->method('delete')->willReturnCallback(function (string $path) use ($storage, $prefix): void {
            if (str_starts_with($path, $prefix)) {
                throw UnableToDeleteFile::atLocation($path, 'Permission denied');
            }
            $storage->delete($path);
        });
        static::getContainer()->set(
            DocumentStorageSubscriber::class,
            new DocumentStorageSubscriber($failing, static::getContainer()->get(DeferredEffects::class)),
        );
    }

    private function createDocument(bool $private = false): Document
    {
        $folder = DocumentFolderGenerator::generateFolderName();
        $this->folders[] = $folder;
        $this->storage()->write(($private ? 'private://' : 'public://').$folder.'/original.txt', 'plain text');

        $document = new Document();
        $document->setPrivate($private);
        $document->setFolder($folder);
        $document->setFilename('original.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->documents[] = (int) $document->getId();

        return $document;
    }

    private function temporaryFile(string $content): File
    {
        $path = sys_get_temp_dir().'/'.uniqid('storage_test_').'.txt';
        file_put_contents($path, $content);

        return new File($path);
    }

    private function reload(Document $document): Document
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function resetManager(): void
    {
        static::getContainer()->get('doctrine')->resetManager();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function runner(): TransactionRunner
    {
        return static::getContainer()->get(TransactionRunner::class);
    }

    private function factory(): DocumentFactory
    {
        return static::getContainer()->get(DocumentFactory::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
