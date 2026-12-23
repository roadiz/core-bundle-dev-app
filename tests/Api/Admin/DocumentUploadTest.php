<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/documents` (multipart upload), `/import` (URL) and `/embed` (media platform): DocumentVoter::CREATE,
 * the Core services' file rules, duplicates reused, folders resolved as readable, dry runs without any effect nor
 * network request, all refused in `/batch`.
 */
final class DocumentUploadTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    // 1x1 transparent PNG
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private string $token;
    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apiup'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testUploadCreatesTheDocumentInTheFolder(): void
    {
        $folder = $this->createFolder();

        $document = $this->upload($this->png(), '../../'.$this->token.' image.png', ['folder' => (string) $folder->getId()]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('image/png', $document['mimeType']);
        self::assertStringNotContainsString('/', $document['filename'], 'The client file name is never a path.');
        self::assertStringEndsWith('.png', $document['filename']);
        self::assertSame([$folder->getId()], array_column($document['folders'], 'id'));
        self::assertFalse(self::getClient()->getResponse()->headers->has('ETag'));
        $stored = $this->em()->find(Document::class, $document['id']);
        self::assertInstanceOf(Document::class, $stored);
        self::assertTrue(static::getContainer()->get('documents.storage')->fileExists((string) $stored->getMountPath()));
    }

    public function testDuplicateIsReusedUnlessAllowed(): void
    {
        $content = $this->png();
        $first = $this->upload($content, 'first.png');
        $again = $this->upload($content, 'again.png');
        $duplicate = $this->upload($content, 'duplicate.png', ['allowDuplicates' => '1']);

        self::assertSame($first['id'], $again['id']);
        self::assertNotSame($first['id'], $duplicate['id']);
    }

    public function testInvalidUploadsAreRefused(): void
    {
        $this->upload('<?php echo 1;', 'shell.php');
        self::assertSame('file', self::assertProblemJson(422)['violations'][0]['propertyPath'] ?? null);

        // An SVG that cannot be sanitized, whatever its name.
        foreach (['', '?dryRun=1'] as $query) {
            $this->upload('<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>', 'image.png', query: $query);
            self::assertSame('file', self::assertProblemJson(422)['violations'][0]['propertyPath'] ?? null);
        }

        $this->upload(null, 'none.png');
        self::assertSame('file', self::assertProblemJson(422)['violations'][0]['propertyPath'] ?? null);

        $this->upload($this->png(), 'folder.png', ['folder' => '999999999']);
        self::assertProblemJson(404);

        $this->upload($this->png(), 'folder.png', ['folder' => 'abc']);
        self::assertProblemJson(422);

        self::createClient()->request('POST', '/api/admin/documents', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            'json' => ['file' => 'image.png'],
        ]);
        self::assertProblemJson(415);
    }

    public function testRightsAndDryRun(): void
    {
        $this->upload($this->png(), 'minimal.png', persona: Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);

        $this->upload($this->png(), 'read-only.png', readOnly: true);
        self::assertProblemJson(403);

        $count = $this->documentCount();
        $result = $this->upload($this->png(), 'dry-run.png', readOnly: true, query: '?dryRun=1');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['documents/new' => ['from' => null, 'to' => 'dry-run.png']], $result['changes']);
        self::assertSame($count, $this->documentCount());

        $this->upload('<?php echo 1;', 'shell.php', query: '?dryRun=1');
        self::assertProblemJson(422);
    }

    /**
     * Document creations and file replacements declare `roadiz_api.batch: false`: an upload cannot be sent as JSON, downloads would hold the
     * batch transaction.
     */
    public function testBatchRefusesDocumentCreations(): void
    {
        foreach (['/api/admin/documents' => ['file' => 'image.png'], '/api/admin/documents/1/file' => ['file' => 'image.png'], '/api/admin/documents/import' => ['url' => 'https://roadiz.invalid/image.png'], '/api/admin/documents/embed' => ['url' => 'https://www.youtube.com/watch?v='.$this->token]] as $path => $body) {
            self::createClient()->request('POST', '/api/admin/batch', [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
                'json' => ['operations' => [['method' => 'POST', 'path' => $path, 'body' => $body]]],
            ]);

            $problem = self::assertProblemJson(422);
            self::assertSame(0, $problem['operationIndex'] ?? null, $path);
            self::assertStringContainsString('cannot be part of a batch', $problem['problem']['detail'] ?? '', $path);
        }
    }

    public function testImportRefusesUnsafeUrlsAndDryRunsWithoutNetwork(): void
    {
        foreach (['http://127.0.0.1/image.png', 'http://localhost/image.png', 'file:///etc/passwd', 'ftp://example.com/image.png'] as $url) {
            $this->post('/api/admin/documents/import', ['url' => $url]);
            self::assertSame('url', self::assertProblemJson(422)['violations'][0]['propertyPath'] ?? null, $url);
        }

        // `.invalid` never resolves: only a dry run, which sends no request, can answer a 200.
        $folder = $this->createFolder();
        $result = $this->post('/api/admin/documents/import?dryRun=1', ['url' => 'https://roadiz.invalid/image.png', 'folder' => $folder->getId()], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['documents/new' => ['from' => null, 'to' => 'https://roadiz.invalid/image.png']], $result['changes']);

        $this->post('/api/admin/documents/import?dryRun=1', ['url' => 'https://roadiz.invalid/image.png'], Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
        $this->post('/api/admin/documents/import?dryRun=1', ['url' => 'https://roadiz.invalid/image.png', 'folder' => 999999999]);
        self::assertProblemJson(404);
    }

    public function testEmbedReusesAnExistingMediaWithoutNetwork(): void
    {
        $url = 'https://www.youtube.com/watch?v='.$this->token;
        $em = $this->em();
        $existing = (new Document())->setEmbedId($url)->setEmbedPlatform('youtube')->setFilename($this->token.'.jpg');
        $em->persist($existing);
        $em->flush();
        $this->created[] = [Document::class, (int) $existing->getId()];
        $folder = $this->createFolder();

        $this->post('/api/admin/documents/embed?dryRun=1', ['url' => 'https://example.com/video']);
        self::assertSame('url', self::assertProblemJson(422)['violations'][0]['propertyPath'] ?? null);

        $check = $this->post('/api/admin/documents/embed?dryRun=1', ['url' => $url, 'folder' => $folder->getId()]);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $check['warnings']);

        $result = $this->post('/api/admin/documents/embed', ['url' => $url, 'folder' => $folder->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$existing->getId()], array_column($result['documents'], 'id'));
        self::assertSame([$folder->getId()], array_column($result['documents'][0]['folders'], 'id'));

        $this->post('/api/admin/documents/embed', ['url' => $url], Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function upload(
        ?string $content,
        string $name,
        array $parameters = [],
        Persona $persona = Persona::EDITOR,
        bool $readOnly = false,
        string $query = '',
    ): array {
        $files = [];
        if (null !== $content) {
            $path = sys_get_temp_dir().'/'.uniqid('api_upload_test_');
            file_put_contents($path, $content);
            $files['file'] = new UploadedFile($path, $name, null, null, true);
        }
        $response = self::createClient()->request('POST', '/api/admin/documents'.$query, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Content-Type' => 'multipart/form-data', 'Accept' => 'application/json'],
            'extra' => ['parameters' => $parameters, 'files' => $files],
        ]);

        return $this->track($response->toArray(false));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $uri, array $body, Persona $persona = Persona::EDITOR, bool $readOnly = false): array
    {
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => $body,
        ]);

        return $this->track($response->toArray(false));
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function track(array $result): array
    {
        if (201 === self::getClient()->getResponse()->getStatusCode() && \is_int($result['id'] ?? null)) {
            $this->created[] = [Document::class, $result['id']];
        }

        return $result;
    }

    /**
     * A PNG unique to the test: the same content is a duplicate.
     */
    private function png(): string
    {
        return base64_decode(self::PNG).$this->token.uniqid();
    }

    private function createFolder(): Folder
    {
        $folder = (new Folder())->setFolderName($this->token.'-'.uniqid());
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    private function documentCount(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents');
    }
}
