<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests\MediaFinders;

use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Documents\MediaFinders\AbstractUnsplashPictureFinder;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class UnsplashPictureFinderTest extends TestCase
{
    public function testFailedRandomCallDoesNotKeepPreviousPhoto(): void
    {
        $client = new MockHttpClient([
            new MockResponse((string) json_encode([
                'id' => 'photo1',
                'description' => 'First photo',
                'width' => 800,
                'urls' => ['full' => 'https://images.example.com/photo1.jpg'],
            ])),
            new MockResponse('', ['http_code' => 404]),
        ]);
        $finder = new class($client, 'client-id') extends AbstractUnsplashPictureFinder {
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

        $this->assertNotNull($finder->getRandom());
        $this->assertSame('photo1', $finder->getEmbedId());

        $this->assertNull($finder->getRandom());
        $this->assertSame('', $finder->getEmbedId());
        $this->assertSame('', $finder->getMediaTitle());
        $this->assertNull($finder->getMediaWidth());
    }
}
