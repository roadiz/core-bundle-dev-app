<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/documents/{id}/download` and `POST /api/admin/documents/download` (DocumentDownloadProcessor):
 * files from the documents storage as attachments, never cached; 404 unless readable, private downloads logged;
 * archives all or nothing and capped; allowed to read-only tokens, refused in batches.
 */
final class DocumentDownloadTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $created = [];
    /** @var list<string> files written in the documents storage */
    private array $files = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apidl'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM log WHERE entity_class = :class AND entity_id IN (:ids)', ['class' => Document::class, 'ids' => array_map('strval', [0, ...$this->created])], ['ids' => ArrayParameterType::STRING]);
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->created]], $types);
        foreach ($this->files as $file) {
            $this->storage()->delete($file);
        }

        parent::tearDown();
    }

    public function testDownloadsAPublicDocument(): void
    {
        // Document::setFilename() sanitizes the name: only safe names reach the header.
        $document = $this->createDocument('poster "été".pdf', content: '%PDF-1.4 public');

        $response = $this->download($document, Persona::EDITOR);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('%PDF-1.4 public', $response->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertResponseHeaderSame('Content-Length', '15');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Content-Security-Policy', 'sandbox');
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename='.$document->getFilename());
        $cacheControl = (string) ($response->getHeaders()['cache-control'][0] ?? '');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        // Public: not logged.
        self::assertSame(0, $this->countLogs($document));
    }

    public function testServesTheRawOriginal(): void
    {
        $raw = $this->createDocument('original.jpg', content: 'original', raw: true);
        $document = $this->createDocument('downscaled.jpg', content: 'downscaled', rawDocument: $raw);

        $response = $this->download($document, Persona::EDITOR);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('original', $response->getContent());
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename='.$raw->getFilename());

        $this->archive([$document->getId()], Persona::EDITOR);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$raw->getFilename() => 'original'],
            $this->zipEntries((string) self::getClient()?->getInternalResponse()->getContent())
        );
    }

    public function testPrivateDocumentDownloadIsVotedAndLogged(): void
    {
        $private = $this->createDocument('private.pdf', private: true, content: 'secret');

        // No ROLE_ACCESS_DOCUMENTS: not revealed, nothing logged.
        $this->download($private, Persona::BACKEND_MINIMAL);
        self::assertProblemJson(404);
        self::assertSame(0, $this->countLogs($private));

        $response = $this->download($private, Persona::EDITOR);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('secret', $response->getContent());
        self::assertSame(1, $this->countLogs($private));
    }

    public function testDocumentWithoutFileIsNotFound(): void
    {
        $document = $this->createDocument('missing.pdf');

        $this->download($document, Persona::EDITOR);

        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayDownload(): void
    {
        $document = $this->createDocument('readonly.pdf', content: 'a');

        $this->download($document, Persona::EDITOR, readOnly: true);
        self::assertResponseStatusCodeSame(200);

        $this->archive([$document->getId()], Persona::EDITOR, readOnly: true);
        self::assertResponseStatusCodeSame(200);
    }

    public function testArchivesDocuments(): void
    {
        $first = $this->createDocument('same.pdf', content: 'first');
        $second = $this->createDocument('other.pdf', private: true, content: 'second');
        $third = $this->createDocument('same.pdf', content: 'third', filename: $first->getFilename());

        $response = $this->archive([$first->getId(), $second->getId(), $third->getId(), $first->getId()], Persona::EDITOR);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
        self::assertMatchesRegularExpression('/^attachment; filename=documents-\d{8}-\d{6}\.zip$/', (string) ($response->getHeaders()['content-disposition'][0] ?? ''));
        // API Platform's test response only reads the content of streamed responses: read the sent one.
        $entries = $this->zipEntries((string) self::getClient()?->getInternalResponse()->getContent());
        self::assertSame([
            $first->getFilename() => 'first',
            $second->getFilename() => 'second',
            $third->getId().'-'.$third->getFilename() => 'third',
        ], $entries);
        self::assertSame(1, $this->countLogs($second));
        self::assertSame(0, $this->countLogs($first));
    }

    public function testArchiveIsAllOrNothing(): void
    {
        $readable = $this->createDocument('readable.pdf', content: 'a');
        $withoutFile = $this->createDocument('nofile.pdf');
        $private = $this->createDocument('private.pdf', private: true, content: 'b');

        // An unknown id: 404, nothing archived.
        $this->archive([$readable->getId(), 999999999], Persona::EDITOR);
        self::assertProblemJson(404);
        // Without ROLE_ACCESS_DOCUMENTS: refused before any document is read, nothing logged.
        $this->archive([$readable->getId(), $private->getId()], Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
        self::assertSame(0, $this->countLogs($private));
        // A document without file: 422.
        $this->archive([$readable->getId(), $withoutFile->getId()], Persona::EDITOR);
        self::assertProblemJson(422);
        // No id.
        $this->archive([], Persona::EDITOR);
        self::assertProblemJson(422);
    }

    public function testArchiveIsCapped(): void
    {
        $document = $this->createDocument('big.pdf', content: 'x', filesize: 268435457);

        $this->archive([$document->getId()], Persona::EDITOR);
        self::assertProblemJson(422);

        $this->archive(range(1, 101), Persona::EDITOR);
        self::assertProblemJson(422);
    }

    public function testArchiveCannotBeBatched(): void
    {
        $document = $this->createDocument('batch.pdf', content: 'a');

        self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['operations' => [['method' => 'POST', 'path' => '/api/admin/documents/download', 'body' => ['ids' => [$document->getId()]]]]],
        ]);

        self::assertProblemJson(422);
    }

    private function download(Document $document, Persona $persona, bool $readOnly = false): ResponseInterface
    {
        $response = self::createClient()->request('GET', '/api/admin/documents/'.$document->getId().'/download', [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
        ]);
        $response->getContent(false);

        return $response;
    }

    /**
     * @param list<int|null> $ids
     */
    private function archive(array $ids, Persona $persona, bool $readOnly = false): ResponseInterface
    {
        $response = self::createClient()->request('POST', '/api/admin/documents/download', [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['ids' => $ids],
        ]);
        $response->getContent(false);

        return $response;
    }

    /**
     * @return array<string, string> content by entry name
     */
    private function zipEntries(string $content): array
    {
        $path = sys_get_temp_dir().'/rz_test_zip_'.bin2hex(random_bytes(8)).'.zip';
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        (new \Symfony\Component\Filesystem\Filesystem())->remove($path);

        return $entries;
    }

    private function createDocument(string $name, bool $private = false, ?string $content = null, ?string $filename = null, ?int $filesize = null, bool $raw = false, ?Document $rawDocument = null): Document
    {
        $em = $this->em();
        $document = (new Document())
            ->setFilename($filename ?? $this->token.'_'.$name)
            ->setMimeType('application/pdf')
            ->setFolder(substr(md5(uniqid('', true)), 0, 12))
            ->setPrivate($private)
            ->setRaw($raw)
            ->setRawDocument(null !== $rawDocument ? $em->getReference(Document::class, $rawDocument->getId()) : null)
            ->setFilesize($filesize ?? (null !== $content ? \strlen($content) : null));
        $em->persist($document);
        $em->flush();
        $this->created[] = (int) $document->getId();
        if (null !== $content) {
            $path = (string) $document->getMountPath();
            $this->storage()->write($path, $content);
            $this->files[] = $path;
        }

        return $document;
    }

    /**
     * Records of the last request logging a download of the document.
     */
    private function countLogs(Document $document): int
    {
        /** @var TestHandler $handler */
        $handler = self::getContainer()->get('monolog.handler.test');

        return \count(array_filter(
            $handler->getRecords(),
            fn (LogRecord $record) => str_starts_with($record->message, 'Private document downloaded:')
                && ($record->context['entity'] ?? null) instanceof Document
                && $record->context['entity']->getId() === $document->getId(),
        ));
    }

    private function storage(): FilesystemOperator
    {
        return self::getContainer()->get('documents.storage');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
