<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use League\Flysystem\MountManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAudioVideoMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentPdfMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentAudioVideoMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentPdfMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\DocumentFinderInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Local copies are deleted when no thumbnail can be made from the document.
 */
final class TemporaryFilesTest extends TestCase
{
    public function testPdf(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick is not available.');
        }
        $before = $this->temporaryFiles();
        $arguments = $this->arguments('application/pdf', 'file.pdf');
        (new DocumentPdfMessageHandler($arguments[0], $arguments[1], ...$arguments[2]))(new DocumentPdfMessage(1));

        self::assertSame([], array_values(array_diff($this->temporaryFiles(), $before)));
    }

    public function testVideo(): void
    {
        $before = $this->temporaryFiles();
        $arguments = $this->arguments('video/mp4', 'file.mp4');
        try {
            (new DocumentAudioVideoMessageHandler($arguments[0], $arguments[1], '/bin/false', ...$arguments[2]))(new DocumentAudioVideoMessage(1));
            self::fail('No thumbnail can be made.');
        } catch (UnrecoverableMessageHandlingException) {
        }

        self::assertSame([], array_values(array_diff($this->temporaryFiles(), $before)));
    }

    /**
     * @return list<string>
     */
    private function temporaryFiles(): array
    {
        return glob(sys_get_temp_dir().'/{pdf_,video_,thumbnail_}*', \GLOB_BRACE) ?: [];
    }

    /**
     * @return array{DocumentFactory, EventDispatcherInterface, array{ManagerRegistry, NullLogger, MountManager}}
     */
    private function arguments(string $mimeType, string $filename): array
    {
        $document = (new Document())->setFolder('folder')->setFilename($filename)->setMimeType($mimeType);
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createMock(ObjectManager::class));
        $storage = $this->createMock(MountManager::class);
        $storage->method('publicUrl')->willReturn('/files/folder/'.$filename);
        $storage->method('readStream')->willReturnCallback(static function () {
            $stream = tmpfile();
            \assert(\is_resource($stream));
            fwrite($stream, 'not a media');
            rewind($stream);

            return $stream;
        });

        return [
            new DocumentFactory($managerRegistry, $storage, $this->createMock(DocumentFinderInterface::class), new NullLogger()),
            $this->createMock(EventDispatcherInterface::class),
            [$managerRegistry, new NullLogger(), $storage],
        ];
    }
}
