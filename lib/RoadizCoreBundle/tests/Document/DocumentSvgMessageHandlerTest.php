<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSvgMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSvgMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;

/**
 * An SVG which cannot be read keeps its size; a storage failure is retried within the transport limits.
 */
final class DocumentSvgMessageHandlerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array{int, int}}> file content, expected size
     */
    public static function contentProvider(): iterable
    {
        yield 'readable' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 20"/>', [30, 20]];
        yield 'empty' => ['', [120, 80]];
        yield 'not an SVG' => ['<html></html>', [120, 80]];
        yield 'not XML' => ['nothing', [120, 80]];
    }

    /**
     * @dataProvider contentProvider
     *
     * @param array{int, int} $expected
     */
    public function testUnreadableSvgKeepsItsSize(string $content, array $expected): void
    {
        $document = $this->document();
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('read')->willReturn($content);

        $this->handler($document, $storage)(new DocumentSvgMessage(1));

        self::assertSame($expected, [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testStorageFailureIsRetriedWithinLimits(): void
    {
        $document = $this->document();
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('fileExists')->willReturn(true);
        $storage->method('read')->willThrowException(UnableToReadFile::fromLocation('image.svg'));

        try {
            $this->handler($document, $storage)(new DocumentSvgMessage(1));
            self::fail('The message must fail to be retried.');
        } catch (\RuntimeException $exception) {
            // Messenger retries a recoverable exception without limit.
            self::assertNotInstanceOf(RecoverableExceptionInterface::class, $exception);
        }
        self::assertSame([120, 80], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    private function document(): Document
    {
        $document = (new Document())->setFilename('image.svg')->setFolder('folder')->setMimeType('image/svg+xml');

        return $document->setImageWidth(120)->setImageHeight(80);
    }

    private function handler(Document $document, FilesystemOperator $storage): DocumentSvgMessageHandler
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createStub(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        return new DocumentSvgMessageHandler(new LockFactory(new InMemoryStore()), $managerRegistry, new NullLogger(), $storage);
    }
}
