<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests\MediaFinders;

use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\MediaFinders\AbstractEmbedFinder;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Documents\Models\SimpleDocument;
use Symfony\Component\HttpClient\MockHttpClient;

final class EmbedFinderEmptyThumbnailTest extends TestCase
{
    public function testDocumentWithoutThumbnailIsCreatedEmpty(): void
    {
        $finder = new class(new MockHttpClient(), 'abc123') extends AbstractEmbedFinder {
            public static function getPlatform(): string
            {
                return 'test';
            }

            public static function supportEmbedUrl(string $embedUrl): bool
            {
                return false;
            }

            public function isEmptyThumbnailAllowed(): bool
            {
                return true;
            }

            public function getMediaFeed(?string $search = null): string
            {
                return '{"id":"abc123"}';
            }

            public function getThumbnailURL(): ?string
            {
                return null;
            }

            public function getMediaTitle(): ?string
            {
                return null;
            }

            public function getMediaDescription(): ?string
            {
                return null;
            }

            public function getMediaCopyright(): ?string
            {
                return null;
            }

            protected function documentExists(ObjectManager $objectManager, string $embedId, ?string $embedPlatform): bool
            {
                return false;
            }

            protected function getExistingDocument(ObjectManager $objectManager, string $embedId, ?string $embedPlatform): ?DocumentInterface
            {
                return null;
            }

            protected function injectMetaInDocument(ObjectManager $objectManager, DocumentInterface $document): DocumentInterface
            {
                return $document;
            }
        };

        $document = new SimpleDocument();
        $factory = $this->createMock(AbstractDocumentFactory::class);
        $factory->expects($this->once())->method('createEmpty')->willReturn($document);
        $factory->expects($this->never())->method('setFile');
        $factory->expects($this->never())->method('getDocument');
        $factory->expects($this->never())->method('createFromFile');

        $result = $finder->createDocumentFromFeed($this->createMock(ObjectManager::class), $factory);

        $this->assertSame($document, $result);
        $this->assertSame('abc123', $document->getEmbedId());
        $this->assertSame('test', $document->getEmbedPlatform());
    }
}
