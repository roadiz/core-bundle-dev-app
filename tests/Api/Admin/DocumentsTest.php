<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\ArrayParameterType;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\ApiBundle\Controller\DocumentPreviewController;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/documents[/{id}]` and `GET /api/admin/documents/{id}/usage`: documents are read
 * with DocumentVoter::READ (and READ_PRIVATE for private ones), custom form answer attachments
 * also need CustomFormAnswerVoter::READ, in the query for collections (totals included). Raw
 * copies are never listed. Document fields of node-sources and tag translations are references,
 * opaque when the document is not readable.
 */
final class DocumentsTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the documents and folders of a test. */
    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'folders' => [], 'custom_forms' => []];
    /** @var list<string> files written in the documents storage */
    private array $files = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apidoc'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM documents_folders WHERE document_id IN (:ids)', ['ids' => [0, ...$this->created['documents']]], $types);
        // Raw copies first (raw_document is SET NULL, but keep the order explicit).
        foreach (['custom_forms', 'documents', 'folders'] as $table) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$this->created[$table]]], $types);
        }
        foreach ($this->files as $file) {
            $this->storage()->delete($file);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        $document = $this->createDocument('auth.pdf');
        foreach (['/api/admin/documents', '/api/admin/documents/'.$document->getId(), '/api/admin/documents/'.$document->getId().'/usage'] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testDocumentAccessIsRequired(): void
    {
        $document = $this->createDocument('access.pdf');
        $secret = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];

        self::createClient()->request('GET', '/api/admin/documents', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
        // READ refused: the document is not revealed.
        self::createClient()->request('GET', '/api/admin/documents/'.$document->getId(), ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/documents/'.$document->getId().'/usage', ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenReads(): void
    {
        $document = $this->createDocument('read-only.pdf');
        $secret = self::credential(CredentialPersona::TOKEN_READONLY);

        foreach (['/api/admin/documents', '/api/admin/documents/'.$document->getId(), '/api/admin/documents/'.$document->getId().'/usage'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * Attachments of custom form answers need ROLE_ACCESS_CUSTOMFORMS (`editor` has not), in the
     * list and its total; raw copies are never listed.
     */
    public function testCollectionOnlyListsReadableDocuments(): void
    {
        $public = $this->createDocument('public.pdf', name: 'Public document');
        $private = $this->createDocument('private.pdf', private: true);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $this->createDocument('raw.jpg', mimeType: 'image/jpeg', raw: true);

        self::assertSame([$public->getId(), $private->getId()], $this->listIds('', Persona::EDITOR));
        self::assertSame([$public->getId(), $private->getId(), $attachment->getId()], $this->listIds('', Persona::ADMIN));

        $collection = $this->list('', Persona::EDITOR);
        self::assertSame(2, $collection['hydra:totalItems']);
        $member = $collection['hydra:member'][0];
        self::assertSame('/api/admin/documents/'.$public->getId(), $member['@id']);
        self::assertSame([
            '@id', '@type', 'id', 'filename', 'mimeType', 'type', 'private', 'embedId', 'embedPlatform', 'imageWidth',
            'imageHeight', 'mediaDuration', 'imageAverageColor', 'filesize', 'hotspot', 'imageCropAlignment',
            'copyrightValidSince', 'copyrightValidUntil', 'url', 'thumbnailUrl', 'original', 'folders', 'translations', 'createdAt',
            'updatedAt',
        ], array_keys($member));
        // `id`: /api/admin/document_translations/{id}/versions.
        $translationId = $this->connection()->fetchOne('SELECT id FROM documents_translations WHERE document_id = ?', [$public->getId()]);
        self::assertSame([['id' => (int) $translationId, 'locale' => 'en', 'name' => 'Public document', 'description' => null, 'copyright' => null, 'externalUrl' => null]], $member['translations']);
    }

    public function testItemIsReadWithItsRights(): void
    {
        $private = $this->createDocument('private.pdf', private: true);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $raw = $this->createDocument('raw.jpg', mimeType: 'image/jpeg', raw: true);

        $document = $this->get('/api/admin/documents/'.$private->getId(), Persona::EDITOR);
        self::assertTrue($document['private']);
        // Private documents never get a public URL.
        self::assertNull($document['url']);

        self::createClient()->request('GET', '/api/admin/documents/'.$attachment->getId(), ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(404);
        self::assertSame($attachment->getId(), $this->get('/api/admin/documents/'.$attachment->getId(), Persona::ADMIN)['id']);

        foreach ([(string) $raw->getId(), (string) \PHP_INT_MAX, 'abc'] as $id) {
            self::createClient()->request('GET', '/api/admin/documents/'.$id, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
            self::assertProblemJson(404);
        }
    }

    public function testPublicDocumentHasItsFileUrlAndFolders(): void
    {
        $folder = $this->createFolder('media');
        $document = $this->createDocument('public.pdf', folders: [$folder]);

        $item = $this->get('/api/admin/documents/'.$document->getId(), Persona::EDITOR);

        self::assertSame('http://localhost/files/apitest/'.$this->token.'_public.pdf', $item['url']);
        self::assertSame([['id' => $folder->getId(), 'label' => $folder->getFolderName(), 'labelLocale' => null]], $item['folders']);
        self::assertSame('pdf', $item['type']);
    }

    public function testThumbnailUrls(): void
    {
        $image = $this->createDocument('image.jpg', mimeType: 'image/jpeg');
        $pdf = $this->createDocument('file.pdf');
        $video = $this->createDocument('video.mp4', mimeType: 'video/mp4');
        $this->createDocument('poster.png', mimeType: 'image/png', original: $video);
        $privateVideo = $this->createDocument('private.mp4', mimeType: 'video/mp4', private: true);
        $this->createDocument('private-poster.png', mimeType: 'image/png', private: true, original: $privateVideo);
        $privateImage = $this->createDocument('private.png', mimeType: 'image/png', private: true);
        $privateSvg = $this->createDocument('private.svg', mimeType: 'image/svg+xml', private: true);
        $this->em()->clear();

        $urls = array_column($this->list('', Persona::EDITOR)['hydra:member'], 'thumbnailUrl', 'id');

        self::assertMatchesRegularExpression('#^http://localhost/assets/[^/]+/apitest/'.$this->token.'_image\.jpg$#', $urls[$image->getId()]);
        self::assertNull($urls[$pdf->getId()]);
        // A public thumbnail stands for its original, a private one never does.
        self::assertMatchesRegularExpression('#^http://localhost/assets/[^/]+/apitest/'.$this->token.'_poster\.png$#', $urls[$video->getId()]);
        self::assertNull($urls[$privateVideo->getId()]);
        self::assertNull($urls[$privateSvg->getId()]);
        self::assertStringStartsWith('http://localhost/api/admin/documents/'.$privateImage->getId().'/preview?_expiration=', $urls[$privateImage->getId()]);
        self::assertSame($urls[$image->getId()], $this->get('/api/admin/documents/'.$image->getId(), Persona::EDITOR)['thumbnailUrl']);
    }

    /**
     * A private image is previewed through a signed, expiring URL, without bearer token; the URL
     * is only issued in the resource of a readable document.
     */
    public function testPrivateImagePreview(): void
    {
        $document = $this->createDocument('preview.png', mimeType: 'image/png', private: true, hash: 'preview-'.$this->token);
        $this->writeFile($document, self::png());
        $pdf = $this->createDocument('preview.pdf', private: true);
        $url = $this->get('/api/admin/documents/'.$document->getId(), Persona::EDITOR)['thumbnailUrl'];
        self::assertIsString($url);

        $response = self::createClient()->request('GET', $url);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'image/webp');
        self::assertStringStartsWith('RIFF', $response->getContent());
        // Browser cache only, until the signature expires.
        $cacheControl = (string) $response->getHeaders()['cache-control'][0];
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('no-store', $cacheControl);
        self::assertMatchesRegularExpression('/max-age=(5[0-9]{2}|600)\b/', $cacheControl);
        self::assertResponseHeaderSame('ETag', '"preview-'.$this->token.'"');
        self::createClient()->request('GET', $url, ['headers' => ['If-None-Match' => '"preview-'.$this->token.'"']]);
        self::assertResponseStatusCodeSame(304);

        $signer = self::getContainer()->get(UriSigner::class);
        self::assertInstanceOf(UriSigner::class, $signer);
        $previewUrl = fn (Document $document) => 'http://localhost/api/admin/documents/'.$document->getId().'/preview';
        // Unsigned, tampered, expired.
        foreach ([
            $previewUrl($document),
            str_replace('/'.$document->getId().'/', '/'.$pdf->getId().'/', $url),
            $signer->sign($previewUrl($document), new \DateTimeImmutable('-1 second')),
        ] as $invalid) {
            self::createClient()->request('GET', $invalid);
            self::assertProblemJson(403);
        }
        // Not an image: no preview, even signed.
        self::createClient()->request('GET', $signer->sign($previewUrl($pdf), new \DateTimeImmutable('+1 minute')));
        self::assertProblemJson(404);
    }

    /**
     * The rendered preview is kept in the application cache by file hash: the file is decoded once
     * (here, still served once the file is gone). Valid requests are limited per IP.
     */
    public function testPrivateImagePreviewIsCachedAndRateLimited(): void
    {
        $document = $this->createDocument('cached.png', mimeType: 'image/png', private: true, hash: 'cached-'.$this->token);
        $this->writeFile($document, self::png());
        $url = $this->get('/api/admin/documents/'.$document->getId(), Persona::EDITOR)['thumbnailUrl'];
        self::assertIsString($url);

        $first = self::createClient()->request('GET', $url)->getContent();
        $this->storage()->delete((string) $document->getMountPath());
        $response = self::createClient()->request('GET', $url);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $response->getContent());

        $factory = self::getContainer()->get('limiter.'.DocumentPreviewController::LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create('ip_127.0.0.1');
        try {
            $limiter->reset();
            self::assertTrue($limiter->consume($limiter->consume(0)->getRemainingTokens())->isAccepted());
            $response = self::createClient()->request('GET', $url);
            self::assertResponseStatusCodeSame(429);
            self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        } finally {
            $limiter->reset();
        }
    }

    /**
     * Private images are not downscaled at upload: a too large one is refused from the header of its file, before
     * decoding, whatever the dimensions stored in database (writable with PATCH).
     */
    public function testTooLargePrivateImageHasNoPreview(): void
    {
        $tooManyPixels = $this->createDocument('huge.png', mimeType: 'image/png', private: true);
        $tooManyPixels->setImageWidth(1)->setImageHeight(1);
        $unknownDimensions = $this->createDocument('unknown.png', mimeType: 'image/png', private: true);
        $wrongDimensions = $this->createDocument('wrong.png', mimeType: 'image/png', private: true);
        $wrongDimensions->setImageWidth(10000)->setImageHeight(5000);
        $this->em()->flush();
        $signer = self::getContainer()->get(UriSigner::class);
        self::assertInstanceOf(UriSigner::class, $signer);

        foreach ([
            // The header of a PNG of 10000x5000 pixels, without image data.
            [$tooManyPixels, "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNC5', 10000, 5000, 8, 2, 0, 0, 0).pack('N', 0), 404],
            [$unknownDimensions, 'not an image', 404],
            [$wrongDimensions, self::png(), 200],
        ] as [$document, $content, $status]) {
            $this->writeFile($document, $content);
            $url = $this->get('/api/admin/documents/'.$document->getId(), Persona::EDITOR)['thumbnailUrl'];
            self::assertIsString($url);
            self::createClient()->request('GET', $url);
            if (200 === $status) {
                self::assertResponseStatusCodeSame(200);
                continue;
            }
            self::assertProblemJson(404);
            self::assertStringContainsString('no-store', (string) self::getClient()->getResponse()?->headers->get('Cache-Control'));
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filterProvider(): iterable
    {
        yield 'private' => ['private=true', ['private.pdf']];
        yield 'public' => ['private=false', ['public.pdf', 'image.jpg', 'twina.pdf', 'twinb.pdf', 'thumbnail.png', 'embed']];
        yield 'mime type family' => ['mimeType=image', ['image.jpg', 'thumbnail.png']];
        yield 'exact mime type' => ['mimeType=image/jpeg', ['image.jpg']];
        yield 'embed platform' => ['embedPlatform=youtube', ['embed']];
        yield 'folder and its sub-folders' => ['folder={folder}', ['image.jpg', 'private.pdf']];
        yield 'filed in a folder' => ['exists[folder]=true', ['image.jpg', 'private.pdf']];
        yield 'filed in no folder' => ['exists[folder]=false', ['public.pdf', 'twina.pdf', 'twinb.pdf', 'thumbnail.png', 'embed']];
        // Replaces the default search on the test token.
        yield 'search in names' => ['search=Holiday%20{token}', ['image.jpg']];
        yield 'duplicates' => ['duplicate=true', ['twina.pdf', 'twinb.pdf']];
        yield 'unused' => ['orphan=true', ['public.pdf', 'private.pdf', 'twina.pdf', 'twinb.pdf', 'embed']];
        // A thumbnail is used by its original.
        yield 'used' => ['orphan=false', ['image.jpg', 'thumbnail.png']];
    }

    /**
     * @dataProvider filterProvider
     *
     * @param list<string> $expected filenames without the test prefix
     */
    public function testFilters(string $query, array $expected): void
    {
        $folder = $this->createFolder('parent');
        $child = $this->createFolder('child', $folder);
        $this->createDocument('public.pdf');
        $this->createDocument('private.pdf', private: true, folders: [$folder]);
        $image = $this->createDocument('image.jpg', mimeType: 'image/jpeg', name: 'Holiday '.$this->token, folders: [$child]);
        $this->createDocument('twina.pdf', hash: 'twin-hash-'.$this->token);
        $this->createDocument('twinb.pdf', hash: 'twin-hash-'.$this->token);
        $this->createDocument('thumbnail.png', mimeType: 'image/png', original: $image);
        $this->createDocument('', mimeType: 'text/html', embed: ['youtube', 'abc'.$this->token], name: 'embed '.$this->token);
        $this->useInNode($image, 'Page level 3');

        $query = strtr($query, ['{folder}' => (string) $folder->getId(), '{token}' => $this->token]);
        $search = str_contains($query, 'search=') ? '' : 'search='.$this->token.'&';
        $response = self::createClient()->request('GET', '/api/admin/documents?itemsPerPage=50&'.$search.$query, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing($expected, array_map(
            fn (array $member) => '' === $member['filename'] ? 'embed' : substr($member['filename'], \strlen($this->token) + 1),
            $response->toArray()['hydra:member'],
        ));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function metadataProvider(): iterable
    {
        yield 'alt in any language' => ['exists[alt]=true', ['named.jpg', 'french.jpg']];
        yield 'no alt in any language' => ['exists[alt]=false', ['bare.jpg', 'blank.jpg']];
        yield 'alt in a language' => ['locale=en&exists[alt]=true', ['named.jpg']];
        yield 'no alt in a language' => ['locale=en&exists[alt]=false', ['bare.jpg', 'blank.jpg', 'french.jpg']];
        yield 'description' => ['exists[description]=true', ['named.jpg']];
        yield 'copyright in a language' => ['locale=fr&exists[copyright]=true', ['french.jpg']];
        yield 'no copyright in a language' => ['locale=fr&exists[copyright]=false', ['named.jpg', 'bare.jpg', 'blank.jpg']];
        yield 'combined' => ['locale=en&exists[alt]=true&exists[description]=true', ['named.jpg']];
    }

    /**
     * `exists[alt|description|copyright]`: blank values and missing translations count as missing.
     *
     * @dataProvider metadataProvider
     *
     * @param list<string> $expected filenames without the test prefix
     */
    public function testMetadataFilters(string $query, array $expected): void
    {
        $em = $this->em();
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Translation::class, $french);
        $named = $this->createDocument('named.jpg', mimeType: 'image/jpeg', name: 'Named '.$this->token);
        $this->createDocument('bare.jpg', mimeType: 'image/jpeg');
        $this->createDocument('blank.jpg', mimeType: 'image/jpeg', name: '  ');
        $frenchDocument = $this->createDocument('french.jpg', mimeType: 'image/jpeg');
        $namedTranslation = $em->getRepository(DocumentTranslation::class)->findOneBy(['document' => $named->getId()]);
        self::assertInstanceOf(DocumentTranslation::class, $namedTranslation);
        $namedTranslation->setDescription('A description');
        $em->persist((new DocumentTranslation())
            ->setName('Nommé')
            ->setCopyright('Photographe')
            ->setDocument($frenchDocument)
            ->setTranslation($french));
        $em->flush();

        // The token is in the file names: search only lists this test's documents.
        $response = self::createClient()->request('GET', '/api/admin/documents?itemsPerPage=50&search='.$this->token.'&'.$query, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing($expected, array_map(
            fn (array $member) => substr($member['filename'], \strlen($this->token) + 1),
            $response->toArray()['hydra:member'],
        ));
    }

    /**
     * Recent images without alternative text in a language; bounds are included, whatever their time zone.
     */
    public function testCreationDateFilter(): void
    {
        $old = $this->createDocument('old.jpg', mimeType: 'image/jpeg');
        $recent = $this->createDocument('recent.jpg', mimeType: 'image/jpeg');
        $named = $this->createDocument('named.jpg', mimeType: 'image/jpeg', name: 'Named');
        $pdf = $this->createDocument('recent.pdf');
        $attachment = $this->attachToAnswer($this->createDocument('answer.jpg', mimeType: 'image/jpeg', private: true));
        $date = new \DateTimeImmutable('2020-06-15 12:00:00');
        foreach ([$old, $recent, $named, $pdf, $attachment] as $document) {
            $this->connection()->executeStatement('UPDATE documents SET created_at = ? WHERE id = ?', [$date->modify($document === $old ? '-1 day' : '+0 day')->format('Y-m-d H:i:s'), $document->getId()]);
        }
        $utc = rawurlencode($date->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        $tokyo = rawurlencode($date->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format(\DATE_ATOM));

        self::assertSame([$recent->getId(), $named->getId(), $pdf->getId()], $this->listIds('&createdAt[after]='.$utc, Persona::EDITOR));
        self::assertSame([$recent->getId(), $named->getId(), $pdf->getId()], $this->listIds('&createdAt[after]='.$tokyo.'&createdAt[before]='.$utc, Persona::EDITOR));
        self::assertSame([$old->getId()], $this->listIds('&createdAt[before]=2020-06-14', Persona::EDITOR));
        // A date without time is the whole day, a time is exact.
        self::assertSame([$recent->getId(), $named->getId(), $pdf->getId()], $this->listIds('&createdAt[after]=2020-06-15&createdAt[before]=2020-06-15', Persona::EDITOR));
        self::assertSame([$old->getId()], $this->listIds('&createdAt[before]=2020-06-15T00:00:00', Persona::EDITOR));
        self::assertSame([$recent->getId()], $this->listIds('&mimeType=image&locale=en&exists[alt]=false&createdAt[after]='.$utc, Persona::EDITOR));
        self::assertSame([$recent->getId(), $named->getId()], $this->listIds('&mimeType=image&locale=fr&exists[alt]=false&createdAt[after]='.$utc, Persona::EDITOR));
        // The attachment is listed with the custom forms role only.
        self::assertSame([$recent->getId(), $attachment->getId()], $this->listIds('&mimeType=image&locale=en&exists[alt]=false&createdAt[after]='.$utc, Persona::ADMIN));
    }

    public function testUnknownLocaleIs400(): void
    {
        self::createClient()->request('GET', '/api/admin/documents?locale=xx&exists[alt]=false', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * As DocumentVoter::READ: a document derived from a private attachment (e.g. the public
     * thumbnail of a PDF answer) is an attachment too, in the list, the duplicate twins and the
     * item.
     */
    public function testDerivativeOfAnAttachmentIsAnAttachment(): void
    {
        $hash = 'derivative-'.$this->token;
        $public = $this->createDocument('public.jpg', mimeType: 'image/jpeg', hash: $hash);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $thumbnail = $this->createDocument('thumbnail.jpg', mimeType: 'image/jpeg', hash: $hash, original: $attachment);

        self::assertSame([$public->getId()], $this->listIds('', Persona::EDITOR));
        self::assertSame(1, $this->list('', Persona::EDITOR)['hydra:totalItems']);
        self::assertSame([], $this->listIds('&duplicate=true', Persona::EDITOR));
        self::createClient()->request('GET', '/api/admin/documents/'.$thumbnail->getId(), ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(404);

        self::assertSame([$public->getId(), $attachment->getId(), $thumbnail->getId()], $this->listIds('', Persona::ADMIN));
        self::assertSame([$public->getId(), $thumbnail->getId()], $this->listIds('&duplicate=true', Persona::ADMIN));
        self::assertSame($thumbnail->getId(), $this->get('/api/admin/documents/'.$thumbnail->getId(), Persona::ADMIN)['id']);
    }

    /**
     * As DocumentVoter::READ: only private documents linked to an answer are attachments; a
     * public one, and the derivatives of a public one, are ordinary documents.
     */
    public function testPublicDocumentLinkedToAnAnswerIsNotAnAttachment(): void
    {
        $hash = 'public-answer-'.$this->token;
        $linked = $this->attachToAnswer($this->createDocument('linked.pdf', hash: $hash));
        $twin = $this->createDocument('twin.pdf', hash: $hash);
        $thumbnail = $this->createDocument('thumbnail.jpg', mimeType: 'image/jpeg', original: $linked);

        self::assertSame([$linked->getId(), $twin->getId(), $thumbnail->getId()], $this->listIds('', Persona::EDITOR));
        self::assertSame([$linked->getId(), $twin->getId()], $this->listIds('&duplicate=true', Persona::EDITOR));
        self::assertSame($linked->getId(), $this->get('/api/admin/documents/'.$linked->getId(), Persona::EDITOR)['id']);
        self::assertSame($thumbnail->getId(), $this->get('/api/admin/documents/'.$thumbnail->getId(), Persona::EDITOR)['id']);

        // The answer is listed in the usage with CustomFormAnswerVoter::READ only.
        self::assertSame(0, $this->usageGroup($linked, 'custom_form_answers', Persona::EDITOR)['total']);
        self::assertCount(1, $this->usageGroup($linked, 'custom_form_answers', Persona::ADMIN)['items']);
    }

    /**
     * A readable document whose only twin is an unreadable attachment is not a duplicate: the
     * filter does not reveal the attachment.
     */
    public function testDuplicateIgnoresUnreadableTwins(): void
    {
        $hash = 'hidden-twin-'.$this->token;
        $document = $this->createDocument('public.pdf', hash: $hash);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true, hash: $hash));

        self::assertSame([], $this->listIds('&duplicate=true', Persona::EDITOR));
        self::assertSame([$document->getId(), $attachment->getId()], $this->listIds('&duplicate=true', Persona::ADMIN));
    }

    public function testCollectionCanBeOrdered(): void
    {
        $first = $this->createDocument('b.pdf');
        $second = $this->createDocument('a.pdf');

        self::assertSame([$second->getId(), $first->getId()], $this->listIds('&order[filename]=asc', Persona::EDITOR));
        self::assertSame([$second->getId(), $first->getId()], $this->listIds('&order[id]=desc', Persona::EDITOR));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'bad boolean' => ['private=maybe', 400];
        yield 'unknown order' => ['order[fileHash]=asc', 400];
        yield 'non-numeric folder' => ['folder=abc', 400];
        yield 'unknown folder' => ['folder='.\PHP_INT_MAX, 404];
        yield 'array search' => ['search[]=a', 400];
        yield 'invalid date' => ['createdAt[after]=yesterdayish', 400];
        yield 'date without bound' => ['createdAt=2020-06-15', 400];
        yield 'unknown date bound' => ['createdAt[around]=2020-06-15', 400];
    }

    /**
     * @dataProvider invalidFilterProvider
     */
    public function testInvalidFilter(string $query, int $status): void
    {
        self::createClient()->request('GET', '/api/admin/documents?'.$query, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertProblemJson($status);
    }

    /**
     * Where a document is used: node-sources the user can read (chroot), tags it can read, custom
     * form answers; hidden usages are not counted.
     */
    public function testUsageOnlyListsReadableUsages(): void
    {
        $document = $this->createDocument('usage.pdf');
        $this->useInNode($document, 'Page level 3');
        $this->useInNode($document, 'Page level 1');
        $tagId = $this->useInTag($document, 'backend');

        self::assertSame(
            ['total' => 1, 'items' => [['node' => $this->nodeId('Page level 3'), 'locale' => 'en', 'title' => 'Page level 3', 'field' => 'images', 'hotspot' => null, 'imageCropAlignment' => null, 'page' => $this->nodeId('Page level 3')]]],
            array_intersect_key($this->usageGroup($document, 'nodes', Persona::EDITOR_CHROOTED), ['total' => 0, 'items' => 0]),
        );
        self::assertSame([['id' => $tagId, 'label' => $this->tagLabel($tagId), 'labelLocale' => 'en']], $this->usageGroup($document, 'tags', Persona::EDITOR_CHROOTED)['items']);
        self::assertSame(0, $this->usageGroup($document, 'custom_form_answers', Persona::EDITOR_CHROOTED)['total']);
        // Attributes need ROLE_ACCESS_ATTRIBUTES, whatever they hold.
        self::assertSame(0, $this->usageGroup($document, 'attributes', Persona::EDITOR_CHROOTED)['total']);

        $nodes = $this->usageGroup($document, 'nodes', Persona::EDITOR);
        self::assertSame(2, $nodes['total']);
        self::assertEqualsCanonicalizing(['Page level 1', 'Page level 3'], array_column($nodes['items'], 'title'));
    }

    public function testUsageListsCustomFormAnswers(): void
    {
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));

        $answers = $this->usageGroup($attachment, 'custom_form_answers', Persona::ADMIN)['items'];

        self::assertCount(1, $answers);
        self::assertSame(['id', 'customForm', 'label'], array_keys($answers[0]));
        self::assertSame('Attachment '.$this->token, $answers[0]['label']);
    }

    /**
     * Document fields of node-sources (`rz source view`): references in position order, with their
     * hotspot and crop alignment; an unreadable document is opaque.
     */
    public function testNodeDocumentFieldsAreReferences(): void
    {
        $public = $this->createDocument('public.pdf', name: 'Public document');
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $this->useInNode($public, 'Page level 3', ['x' => 0.5, 'y' => 0.25]);
        $this->useInNode($attachment, 'Page level 3');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 3'), [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $fields = $response->toArray()['sources'][0]['fields'];

        self::assertSame([
            ['id' => $public->getId(), 'label' => 'Public document', 'labelLocale' => 'en', 'accessible' => true, 'hotspot' => ['x' => 0.5, 'y' => 0.25], 'imageCropAlignment' => null],
            ['id' => $attachment->getId(), 'label' => null, 'labelLocale' => null, 'accessible' => false, 'hotspot' => null, 'imageCropAlignment' => null],
        ], $fields['images']);
        self::assertSame([], $fields['header_image']);
        self::assertStringNotContainsString($this->token.'_answer', (string) self::getClient()->getResponse()->getContent());
    }

    public function testTagTranslationDocumentsAreReferences(): void
    {
        $public = $this->createDocument('public.pdf');
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true));
        $tagId = $this->useInTag($public, 'backend');
        $this->useInTag($attachment, 'backend');

        $tag = $this->get('/api/admin/tags/'.$tagId, Persona::EDITOR);

        self::assertSame([
            ['id' => $public->getId(), 'label' => $this->token.'_public.pdf', 'labelLocale' => null, 'accessible' => true],
            ['id' => $attachment->getId(), 'label' => null, 'labelLocale' => null, 'accessible' => false],
        ], $tag['translations'][0]['documents']);
    }

    /**
     * The hotspot set on a usage is told apart from the one of the document.
     */
    public function testUsageGivesItsOverriddenHotspot(): void
    {
        $document = $this->createDocument('hotspot.jpg', mimeType: 'image/jpeg');
        $this->em()->find(Document::class, $document->getId())?->setHotspot(['x' => 0.1, 'y' => 0.1]);
        $this->em()->flush();
        $this->useInNode($document, 'Page level 1');
        $this->useInNode($document, 'Page level 3', ['x' => 0.5, 'y' => 0.25]);

        $hotspots = array_column($this->usageGroup($document, 'nodes', Persona::EDITOR)['items'], 'hotspot', 'title');
        self::assertSame(null, $hotspots['Page level 1']);
        self::assertSame(['x' => 0.5, 'y' => 0.25], $hotspots['Page level 3']);
    }

    /**
     * `GET /api/admin/folders/document_counts`: `subtree` is the total of `/documents?folder=`, whatever the rights,
     * `direct` leaves the sub-folders out.
     */
    public function testFolderDocumentCountsMatchTheDocumentList(): void
    {
        $root = $this->createFolder('root');
        $left = $this->createFolder('left', $root);
        $right = $this->createFolder('right', $root);
        $deep = $this->createFolder('deep', $left);
        $empty = $this->createFolder('empty');
        $this->createDocument('root.pdf', folders: [$root]);
        $this->createDocument('shared.pdf', folders: [$left, $right]);
        $this->createDocument('private.pdf', private: true, folders: [$deep]);
        $video = $this->createDocument('video.mp4', mimeType: 'video/mp4', folders: [$deep]);
        $this->createDocument('thumbnail.jpg', mimeType: 'image/jpeg', folders: [$deep], original: $video);
        $this->createDocument('raw.jpg', mimeType: 'image/jpeg', raw: true, folders: [$root, $deep]);
        $attachment = $this->attachToAnswer($this->createDocument('answer.pdf', private: true, folders: [$root]));
        $this->createDocument('answer.jpg', mimeType: 'image/jpeg', folders: [$right], original: $attachment);

        $folders = [$root, $left, $right, $deep, $empty];
        $uri = '/api/admin/folders/document_counts?'.implode('&', array_map(fn (Folder $folder) => 'id[]='.$folder->getId(), $folders)).'&id[]=abc&id[]='.\PHP_INT_MAX;
        foreach ([
            [Persona::EDITOR, [[1, 5], [1, 4], [1, 1], [3, 3], [0, 0]]],
            // With ROLE_ACCESS_CUSTOMFORMS, the attachment and its derivative too.
            [Persona::ADMIN, [[2, 7], [1, 4], [2, 2], [3, 3], [0, 0]]],
        ] as [$persona, $expected]) {
            $items = $this->get($uri, $persona)['items'];
            self::assertCount(\count($folders), $items);
            foreach ($folders as $i => $folder) {
                self::assertSame(['direct' => $expected[$i][0], 'subtree' => $expected[$i][1]], $items[$folder->getId()], $folder->getFolderName());
                self::assertSame($expected[$i][1], $this->get('/api/admin/documents?folder='.$folder->getId(), $persona)['hydra:totalItems'], $folder->getFolderName());
            }
        }

        // As many queries for one folder as for all of them.
        self::assertSame($this->countQueries('/api/admin/folders/document_counts?id='.$empty->getId()), $this->countQueries($uri));
    }

    public function testFolderDocumentCountsAccessAndParameters(): void
    {
        $uri = '/api/admin/folders/document_counts';
        self::createClient()->request('GET', $uri.'?id[]=1');
        self::assertProblemJson(401);
        self::createClient()->request('GET', $uri.'?id[]=1', ['auth_bearer' => self::personaApiToken(Persona::USER_MANAGER)['secret']]);
        self::assertProblemJson(403);
        foreach (['', '?id[a]=1', '?'.implode('&', array_map(fn (int $id) => 'id[]='.$id, range(1, 101)))] as $query) {
            self::createClient()->request('GET', $uri.$query, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
            self::assertProblemJson(400);
        }
        // An empty JSON object, not a list.
        $response = self::createClient()->request('GET', $uri.'?id[]='.\PHP_INT_MAX, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"items":{}', $response->getContent());
    }

    private function countQueries(string $uri): int
    {
        $client = self::createClient();
        $client->enableProfiler();
        $client->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseIsSuccessful();
        $collector = $client->getProfile()?->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        // Folders, documents and their relations only: the token bookkeeping may differ between requests.
        return \count(array_filter($collector->getQueries()['default'] ?? [], fn (array $query) => 1 === preg_match('#\b(folders|documents)#', $query['sql'])));
    }

    /**
     * @return array<string, mixed>
     */
    private function usageGroup(Document $document, string $key, Persona $persona): array
    {
        $groups = $this->get('/api/admin/documents/'.$document->getId().'/usage', $persona)['groups'];
        $group = array_values(array_filter($groups, fn (array $group) => $key === $group['key']))[0] ?? null;
        self::assertIsArray($group, 'No '.$key.' usage group.');

        return $group;
    }

    /**
     * @return list<int>
     */
    private function listIds(string $query, Persona $persona): array
    {
        return array_column($this->list($query, $persona)['hydra:member'], 'id');
    }

    /**
     * Documents of this test only (their filename starts with the test token).
     *
     * @return array<string, mixed>
     */
    private function list(string $query, Persona $persona): array
    {
        return $this->get('/api/admin/documents?itemsPerPage=50&search='.$this->token.$query, $persona);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * Document without file, named after the test token.
     *
     * @param list<Folder>               $folders
     * @param array{string, string}|null $embed   platform and id
     */
    private function createDocument(
        string $filename,
        string $mimeType = 'application/pdf',
        bool $private = false,
        bool $raw = false,
        ?string $name = null,
        ?string $hash = null,
        array $folders = [],
        ?Document $original = null,
        ?array $embed = null,
    ): Document {
        $em = $this->em();
        $document = (new Document())
            ->setFilename('' !== $filename ? $this->token.'_'.$filename : '')
            ->setMimeType($mimeType)
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw)
            ->setFileHash($hash)
            ->setFileHashAlgorithm(null !== $hash ? 'sha256' : null)
            ->setOriginal(null !== $original ? $em->getReference(Document::class, $original->getId()) : null)
            ->setEmbedPlatform($embed[0] ?? null)
            ->setEmbedId($embed[1] ?? null);
        $em->persist($document);
        if (null !== $name) {
            $em->persist((new DocumentTranslation())
                ->setName($name)
                ->setDocument($document)
                ->setTranslation($this->defaultTranslation()));
        }
        foreach ($folders as $folder) {
            $em->find(Folder::class, $folder->getId())?->addDocument($document);
        }
        $em->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    private function createFolder(string $name, ?Folder $parent = null): Folder
    {
        $em = $this->em();
        $folder = (new Folder())->setFolderName($this->token.'-'.$name);
        if (null !== $parent) {
            $folder->setParent($em->find(Folder::class, $parent->getId()));
        }
        $em->persist($folder);
        $em->flush();
        $this->created['folders'][] = (int) $folder->getId();

        return $folder;
    }

    /**
     * Attaches the document to the answer of a new custom form.
     */
    private function attachToAnswer(Document $document): Document
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Attachment '.$this->token);
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($em->getReference(Document::class, $document->getId()));
        $em->persist($attribute);
        $em->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $document;
    }

    /**
     * @param array<string, float>|null $hotspot
     */
    private function useInNode(Document $document, string $title, ?array $hotspot = null): void
    {
        $em = $this->em();
        $source = $em->find(NodesSources::class, (int) $this->connection()->fetchOne('SELECT id FROM nodes_sources WHERE title = ?', [$title]));
        self::assertInstanceOf(NodesSources::class, $source);
        $position = (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nodes_sources_documents WHERE ns_id = ? AND field_name = 'images'", [$source->getId()]);
        $em->persist((new NodesSourcesDocuments($source, $em->getReference(Document::class, $document->getId())))
            ->setFieldName('images')
            ->setHotspot($hotspot)
            ->setPosition($position + 1));
        $em->flush();
    }

    /**
     * Adds the document to the default translation of a fixture tag.
     *
     * @return int the tag id
     */
    private function useInTag(Document $document, string $tagName): int
    {
        $em = $this->em();
        $tagId = (int) $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$tagName]);
        $tagTranslation = $em->getRepository(TagTranslation::class)->findOneBy(['tag' => $tagId, 'translation' => $this->defaultTranslation()]);
        self::assertInstanceOf(TagTranslation::class, $tagTranslation);
        $position = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tags_translations_documents WHERE tag_translation_id = ?', [$tagTranslation->getId()]);
        $em->persist((new TagTranslationDocuments($tagTranslation, $em->getReference(Document::class, $document->getId())))->setPosition($position + 1));
        $em->flush();

        return $tagId;
    }

    /**
     * Tag name in the default translation.
     */
    private function tagLabel(int $tagId): string
    {
        return (string) $this->connection()->fetchOne(
            'SELECT tt.name FROM tags_translations tt INNER JOIN translations t ON t.id = tt.translation_id WHERE tt.tag_id = ? AND t.default_translation = 1',
            [$tagId],
        );
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function nodeId(string $title): int
    {
        $id = $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', [$title]);
        self::assertNotFalse($id, $title.' node is missing: load fixtures first.');

        return (int) $id;
    }

    /** A valid 1×1 PNG image. */
    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    private function writeFile(Document $document, string $content): void
    {
        $path = (string) $document->getMountPath();
        $this->storage()->write($path, $content);
        $this->files[] = $path;
    }

    private function storage(): FilesystemOperator
    {
        return self::getContainer()->get('documents.storage');
    }
}
