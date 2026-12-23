<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `PATCH /api/admin/documents/{id}` (DocumentUpdater), `POST /api/admin/documents/{id}/file` (DocumentFileReplacer)
 * and `PATCH /api/admin/documents/{id}/translations/{locale}` (DocumentUpdater::updateTranslation): the document is
 * read as its item (404 unless readable), EDIT is voted on it, then the services vote and validate each change.
 * The ETag of a document leaves out its signed `thumbnailUrl`.
 */
final class DocumentWritesTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->prefix = 'apidocw'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Removed through the entity manager: their stored files are deleted with them.
        $ids = [...$this->created, ...array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT id FROM documents WHERE filename LIKE ?',
            ['original_%'.$this->prefix.'%']
        ))];
        foreach (array_reverse($ids) as $id) {
            $document = $em->find(Document::class, $id);
            if (null !== $document) {
                $em->remove($document);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testPatchRenamesKeepingTheExtensionAndIgnoresTheMimeType(): void
    {
        $id = $this->createDocument('poster.pdf');

        $response = $this->patch($id, Persona::EDITOR, ['filename' => $this->prefix.'_renamed.pdf', 'mimeType' => 'image/png', 'imageCropAlignment' => 'top']);
        self::assertResponseStatusCodeSame(200);
        $document = $response->toArray();
        self::assertSame([$this->prefix.'_renamed.pdf', 'application/pdf', 'top'], [$document['filename'], $document['mimeType'], $document['imageCropAlignment']]);
        self::assertNotEmpty($response->getHeaders()['etag'][0] ?? null);

        $problem = $this->patch($id, Persona::EDITOR, ['filename' => $this->prefix.'_renamed.png'])->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['filename'], array_column($problem['violations'], 'propertyPath'));

        $problem = $this->patch($id, Persona::EDITOR, ['filename' => null, 'imageCropAlignment' => 'nowhere'])->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['filename'], array_column($problem['violations'], 'propertyPath'));
        $problem = $this->patch($id, Persona::EDITOR, ['imageCropAlignment' => 'nowhere', 'imageAverageColor' => 'red', 'embedPlatform' => 'unknown-platform'])->toArray(false);
        self::assertProblemJson(422);
        self::assertEqualsCanonicalizing(['imageCropAlignment', 'imageAverageColor', 'embedPlatform'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testEachChangedValueIsVoted(): void
    {
        $id = $this->createDocument('privacy.pdf');

        // ROLE_ACCESS_DOCUMENTS_PRIVACY (TOGGLE_PRIVATE), ROLE_ACCESS_DOCUMENTS_LIMITATIONS (EDIT_LIMITATIONS).
        $this->patch($id, Persona::EDITOR, ['private' => true]);
        self::assertProblemJson(403);
        $this->patch($id, Persona::EDITOR, ['copyrightValidUntil' => '2030-01-01T00:00:00+00:00']);
        self::assertProblemJson(403);
        // Unchanged values are not voted.
        $this->patch($id, Persona::EDITOR, ['private' => false, 'copyrightValidUntil' => null]);
        self::assertResponseStatusCodeSame(200);

        $document = $this->patch($id, Persona::ADMIN, ['private' => true, 'copyrightValidUntil' => '2030-01-01T00:00:00+00:00'])->toArray();
        self::assertTrue($document['private']);
        self::assertNull($document['url']);
        self::assertStringStartsWith('2030-01-01', (string) $document['copyrightValidUntil']);

        // Not readable: 404 before any vote.
        $this->patch($id, Persona::BACKEND_MINIMAL, ['private' => false]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $id = $this->createDocument('dry.pdf');
        $body = ['filename' => $this->prefix.'_dry_renamed.pdf'];

        $this->patch($id, Persona::EDITOR, $body, readOnly: true);
        self::assertProblemJson(403);

        $result = $this->patch($id, Persona::EDITOR, $body, '?dryRun=1', readOnly: true)->toArray();
        self::assertSame(['from' => $this->prefix.'_dry.pdf', 'to' => $this->prefix.'_dry_renamed.pdf'], $result['changes']['documents/'.$id.'/filename']);
        self::assertNotEmpty($result['warnings']);
        self::assertSame($this->prefix.'_dry.pdf', $this->read($id)['filename']);
    }

    public function testEtagIgnoresTheSignedThumbnailUrl(): void
    {
        $id = $this->createDocument('private.jpg', 'image/jpeg', private: true);

        $first = $this->get($id);
        // The signed URL expires a second later.
        sleep(1);
        $second = $this->get($id);
        self::assertNotSame($first->toArray()['thumbnailUrl'], $second->toArray()['thumbnailUrl']);
        $etag = $first->getHeaders()['etag'][0] ?? '';
        self::assertMatchesRegularExpression('#^"[A-Za-z0-9_-]{22}"$#', $etag);
        self::assertSame($etag, $second->getHeaders()['etag'][0] ?? null);

        $response = $this->patch($id, Persona::EDITOR, ['imageCropAlignment' => 'left'], ifMatch: $etag);
        self::assertResponseStatusCodeSame(200);
        $updated = $response->getHeaders()['etag'][0] ?? null;
        self::assertNotSame($etag, $updated);
        self::assertSame($updated, $this->get($id)->getHeaders()['etag'][0] ?? null);

        $this->patch($id, Persona::EDITOR, ['imageCropAlignment' => 'right'], ifMatch: $etag);
        self::assertProblemJson(412);
        self::assertSame('left', $this->read($id)['imageCropAlignment']);
    }

    public function testTranslationsAreWrittenThroughTheServiceAndNeverDeleted(): void
    {
        $id = $this->createDocument('translated.pdf');

        $response = $this->translation($id, 'fr', ['name' => 'Affiche', 'copyright' => '© Studio']);
        self::assertResponseStatusCodeSame(201);
        $translations = array_column($response->toArray()['translations'], null, 'locale');
        self::assertSame(['Affiche', '© Studio', null], [$translations['fr']['name'], $translations['fr']['copyright'], $translations['fr']['description']]);

        $result = $this->translation($id, 'fr', ['description' => 'Une affiche', 'id' => 1, 'foo' => 'bar', 'copyright' => '© Studio'], '?dryRun=1')->toArray();
        // The changes of DocumentUpdater::checkTranslation(), other keys ignored.
        self::assertSame(['documents/'.$id.'/translations/fr/description' => ['from' => null, 'to' => 'Une affiche']], $result['changes']);

        $this->translation($id, 'fr', ['description' => 'Une affiche']);
        self::assertResponseStatusCodeSame(200);
        $translations = array_column($this->read($id)['translations'], null, 'locale');
        self::assertSame(['Affiche', 'Une affiche'], [$translations['fr']['name'], $translations['fr']['description']]);

        $listed = self::createClient()->request('GET', '/api/admin/documents/'.$id.'/translations', ['auth_bearer' => $this->token(Persona::EDITOR)])->toArray();
        self::assertContains('fr', array_column($listed['translations'], 'locale'));

        $problem = $this->translation($id, 'fr', ['name' => str_repeat('a', 251)])->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['name'], array_column($problem['violations'], 'propertyPath'));

        self::createClient()->request('DELETE', '/api/admin/documents/'.$id.'/translations/fr', ['auth_bearer' => $this->token(Persona::EDITOR)]);
        self::assertResponseStatusCodeSame(405);
    }

    public function testFileIsReplacedAndValidatedByCore(): void
    {
        $id = $this->createDocument('file.txt', 'text/plain', content: 'old content');

        $result = $this->replaceFile($id, $this->upload($this->prefix.'_table.csv', "a,b\n1,2"), '?dryRun=1')->toArray();
        self::assertSame($this->prefix.'_table.csv', $result['changes']['documents/'.$id.'/filename']['to']);
        self::assertSame($this->prefix.'_file.txt', $this->read($id)['filename']);

        $response = $this->replaceFile($id, $this->upload($this->prefix.'_table.csv', "a,b\n1,2"), keepPrevious: true);
        self::assertResponseStatusCodeSame(200);
        $document = $response->toArray();
        self::assertSame($this->prefix.'_table.csv', $document['filename']);
        self::assertStringStartsWith('text/', $document['mimeType']);
        self::assertNotEmpty($response->getHeaders()['etag'][0] ?? null);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM documents WHERE filename LIKE ?', ['original_%'.$this->prefix.'_file.txt']));

        $problem = $this->replaceFile($id, $this->upload($this->prefix.'_shell.php', '<?php echo 1;'))->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['file'], array_column($problem['violations'], 'propertyPath'));

        // An SVG that cannot be sanitized.
        foreach (['?dryRun=1', ''] as $query) {
            $problem = $this->replaceFile($id, $this->upload($this->prefix.'_image.svg', '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>'), $query)->toArray(false);
            self::assertProblemJson(422);
            self::assertSame(['file'], array_column($problem['violations'], 'propertyPath'));
        }
        self::assertSame($this->prefix.'_table.csv', $this->read($id)['filename']);

        $problem = $this->replaceFile($id, null)->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['file'], array_column($problem['violations'], 'propertyPath'));

        $this->replaceFile($id, $this->upload($this->prefix.'_other.csv', 'c'), readOnly: true);
        self::assertProblemJson(403);
        $this->replaceFile($id, $this->upload($this->prefix.'_other.csv', 'c'), persona: Persona::BACKEND_MINIMAL);
        self::assertProblemJson(404);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(int $id, Persona $persona, array $body, string $query = '', bool $readOnly = false, ?string $ifMatch = null): ResponseInterface
    {
        return self::createClient()->request('PATCH', '/api/admin/documents/'.$id.$query, [
            'auth_bearer' => $this->token($persona, $readOnly),
            'headers' => ['Content-Type' => 'application/merge-patch+json', ...null !== $ifMatch ? ['If-Match' => $ifMatch] : []],
            'json' => $body,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function translation(int $id, string $locale, array $body, string $query = ''): ResponseInterface
    {
        return self::createClient()->request('PATCH', '/api/admin/documents/'.$id.'/translations/'.$locale.$query, [
            'auth_bearer' => $this->token(Persona::EDITOR),
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => $body,
        ]);
    }

    private function replaceFile(int $id, ?UploadedFile $file, string $query = '', bool $keepPrevious = false, bool $readOnly = false, Persona $persona = Persona::EDITOR): ResponseInterface
    {
        return self::createClient()->request('POST', '/api/admin/documents/'.$id.'/file'.$query, [
            'auth_bearer' => $this->token($persona, $readOnly),
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => [
                'parameters' => $keepPrevious ? ['keepPrevious' => '1'] : [],
                'files' => null !== $file ? ['file' => $file] : [],
            ],
        ]);
    }

    private function get(int $id): ResponseInterface
    {
        $response = self::createClient()->request('GET', '/api/admin/documents/'.$id, ['auth_bearer' => $this->token(Persona::EDITOR)]);
        self::assertResponseStatusCodeSame(200);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $id): array
    {
        return $this->get($id)->toArray();
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('api_document_file_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function token(Persona $persona, bool $readOnly = false): string
    {
        return static::personaApiToken($persona, $readOnly)['secret'];
    }

    private function createDocument(string $filename, string $mimeType = 'application/pdf', bool $private = false, ?string $content = null): int
    {
        $document = (new Document())
            ->setFilename($this->prefix.'_'.$filename)
            ->setMimeType($mimeType)
            ->setFolder(DocumentFolderGenerator::generateFolderName())
            ->setPrivate($private);
        if (null !== $content) {
            static::getContainer()->get('documents.storage')->write((string) $document->getMountPath(), $content);
        }
        $em = $this->em();
        $em->persist($document);
        $em->flush();
        $this->created[] = (int) $document->getId();

        return (int) $document->getId();
    }
}
