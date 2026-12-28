<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Document;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentRawMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\AbstractDocumentMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * A document that ends its worker is given up after two attempts. A lost worker never reaches the end of the handler:
 * it is simulated by restoring the cache as it was during the attempt.
 */
final class DocumentMessageCrashTest extends TestCase
{
    public function testMessageIsGivenUpAfterTwoCrashes(): void
    {
        $document = (new Document())->setFolder('folder')->setFilename('image.jpg')->setMimeType('image/jpeg');
        $cache = new ArrayAdapter();
        $attempts = 0;
        $during = [];
        $handler = $this->handler($document, $cache, function () use (&$attempts, &$during, $cache): void {
            ++$attempts;
            $during = $cache->getValues();
        });
        $crash = static function () use ($handler, $cache, &$during): void {
            $handler(new DocumentRawMessage(1));
            foreach ($during as $key => $value) {
                $cache->save($cache->getItem($key)->set(unserialize($value)));
            }
        };

        $crash();
        $crash();
        self::assertSame(2, $attempts);
        try {
            $handler(new DocumentRawMessage(1));
            self::fail('The message should be given up.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            self::assertStringContainsString('document 1', $exception->getMessage());
        }
        self::assertSame(2, $attempts);

        // Retried by hand.
        $handler(new DocumentRawMessage(1));
        self::assertSame(3, $attempts);

        // Another file of the same document.
        $crash();
        $crash();
        $document->setFilename('other.jpg');
        $handler(new DocumentRawMessage(1));
        self::assertSame(6, $attempts);
    }

    public function testSuccessAndExceptionsAreNotCrashes(): void
    {
        $document = (new Document())->setFolder('folder')->setFilename('image.jpg')->setMimeType('image/jpeg');
        $cache = new ArrayAdapter();
        $attempts = 0;
        $handler = $this->handler($document, $cache, function () use (&$attempts): void {
            if (++$attempts > 3) {
                throw new \RuntimeException('Storage is not available.');
            }
        });

        for ($i = 0; $i < 6; ++$i) {
            try {
                $handler(new DocumentRawMessage(1));
            } catch (\RuntimeException $exception) {
                self::assertSame('Storage is not available.', $exception->getMessage());
            }
        }

        self::assertSame(6, $attempts);
        self::assertSame([], $cache->getValues());
    }

    private function handler(Document $document, ArrayAdapter $cache, \Closure $process): AbstractDocumentMessageHandler
    {
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturn($document);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getRepository')->willReturn($repository);
        $managerRegistry->method('getManager')->willReturn($this->createMock(ObjectManager::class));
        $handler = new class($managerRegistry, new NullLogger(), $this->createMock(FilesystemOperator::class), $process) extends AbstractDocumentMessageHandler {
            public function __construct(ManagerRegistry $managerRegistry, NullLogger $logger, FilesystemOperator $storage, private readonly \Closure $process)
            {
                parent::__construct($managerRegistry, $logger, $storage);
            }

            protected function supports(DocumentInterface $document): bool
            {
                return true;
            }

            protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void
            {
                ($this->process)();
            }
        };
        $handler->setCrashCache($cache);

        return $handler;
    }
}
