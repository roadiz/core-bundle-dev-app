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
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Folder writes (FolderManager) and `PUT /api/admin/documents/{id}/folders` (DocumentFolderLinker): the folder or
 * document is read as its item (404 unless readable), then the service votes, validates, saves and logs.
 */
final class FolderWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the folders of a test. */
    private string $token;
    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apifw'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM documents_folders WHERE document_id IN (:ids)', ['ids' => [0, ...$this->documents]], $types);
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], $types);
        // Children first (parent_id has no cascade on every engine).
        $ids = $connection->fetchFirstColumn('SELECT id FROM folders WHERE folder_name LIKE ? ORDER BY id DESC', [$this->token.'%']);
        foreach ($ids as $id) {
            $connection->executeStatement('DELETE FROM folders WHERE id = ?', [$id]);
        }

        parent::tearDown();
    }

    public function testCreatesRootAndChildFolders(): void
    {
        $root = $this->send('POST', '/api/admin/folders', Persona::EDITOR, ['folderName' => $this->token.' Root', 'color' => '#ff0000']);
        self::assertResponseStatusCodeSame(201);
        $root = $root->toArray();
        self::assertSame($this->token.'-root', $root['folderName']);
        self::assertSame('#ff0000', $root['color']);
        self::assertNull($root['parent']);
        // Named in the default translation after the folder name.
        self::assertSame([['locale' => 'en', 'name' => $this->token.' Root']], $root['translations']);

        $child = $this->send('POST', '/api/admin/folders/'.$root['id'].'/children', Persona::EDITOR, ['folderName' => $this->token.'-child', 'visible' => false]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($root['id'], $child->toArray()['parent']);
        self::assertFalse($child->toArray()['visible']);

        // A used or blank folder name is a violation.
        $this->send('POST', '/api/admin/folders', Persona::EDITOR, ['folderName' => $this->token.'-root']);
        self::assertSame(['folderName'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/folders', Persona::EDITOR, ['folderName' => '']);
        self::assertProblemJson(422);

        // Dry run: nothing created.
        $result = $this->send('POST', '/api/admin/folders?dryRun=1', Persona::EDITOR, ['folderName' => $this->token.'-dry'])->toArray();
        self::assertSame(['folders/new' => ['from' => null, 'to' => $this->token.'-dry']], $result['changes']);
        self::assertNull($this->folderId('dry'));

        // Without the documents role: 403 at the root, 404 under a folder.
        $this->send('POST', '/api/admin/folders', Persona::BACKEND_MINIMAL, ['folderName' => $this->token.'-denied']);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/folders/'.$root['id'].'/children', Persona::BACKEND_MINIMAL, ['folderName' => $this->token.'-denied']);
        self::assertProblemJson(404);
        self::assertNull($this->folderId('denied'));
    }

    public function testPatchIsAMergePatchWithEtag(): void
    {
        $folder = $this->createFolder('patched');
        $uri = '/api/admin/folders/'.$folder;
        $etag = $this->etag($uri);
        // Stable representation: the same ETag on each read.
        self::assertSame($etag, $this->etag($uri));

        $response = $this->send('PATCH', $uri, Persona::EDITOR, ['locked' => true, 'color' => null, 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $item = $response->toArray();
        self::assertTrue($item['locked']);
        self::assertSame('#000000', $item['color']);
        self::assertSame($this->token.'-patched', $item['folderName']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        // Stale ETag.
        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => false], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // null on a non-nullable property, a value of the wrong type.
        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => null, 'locked' => 'yes']);
        self::assertEqualsCanonicalizing(['visible', 'locked'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('PATCH', $uri, Persona::BACKEND_MINIMAL, ['visible' => false]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $folder = $this->createFolder('readonly');
        $uri = '/api/admin/folders/'.$folder;

        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => false], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::EDITOR, ['visible' => false], readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['folders/'.$folder.'/visible' => ['from' => true, 'to' => false]], $result['changes']);
    }

    public function testDeleteRefusesALockedDescendant(): void
    {
        $parent = $this->createFolder('parent');
        $child = $this->createFolder('child', $parent);
        $locked = $this->createFolder('locked', $child, locked: true);

        // Without the delete role.
        $this->send('DELETE', '/api/admin/folders/'.$parent, Persona::EDITOR);
        self::assertProblemJson(403);

        $this->send('DELETE', '/api/admin/folders/'.$parent, Persona::ADMIN);
        self::assertSame(['children'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('PATCH', '/api/admin/folders/'.$locked, Persona::ADMIN, ['locked' => false]);
        self::assertResponseStatusCodeSame(200);
        $result = $this->send('DELETE', '/api/admin/folders/'.$parent.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertCount(3, $result['changes']);
        self::assertNotNull($this->em()->find(Folder::class, $parent));

        $this->send('DELETE', '/api/admin/folders/'.$parent, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertNull($this->em()->find(Folder::class, $child));
    }

    public function testMoveRefusesACycle(): void
    {
        $parent = $this->createFolder('parent');
        $child = $this->createFolder('child', $parent);
        $other = $this->createFolder('other');

        $this->send('POST', '/api/admin/folders/'.$parent.'/move', Persona::EDITOR, ['parent' => $child]);
        self::assertSame(['parent'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('POST', '/api/admin/folders/'.$child.'/move', Persona::EDITOR, ['parent' => 999999999]);
        self::assertProblemJson(404);

        $moved = $this->send('POST', '/api/admin/folders/'.$child.'/move', Persona::EDITOR, ['parent' => $other])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame($other, $moved['parent']);

        // Absent parent: stays under the current one; null: the root.
        self::assertSame($other, $this->send('POST', '/api/admin/folders/'.$child.'/move', Persona::EDITOR, ['position' => 3])->toArray()['parent']);
        self::assertNull($this->send('POST', '/api/admin/folders/'.$child.'/move', Persona::EDITOR, ['parent' => null])->toArray()['parent']);
    }

    public function testTranslationsAreWrittenByTheService(): void
    {
        $folder = $this->createFolder('translated');
        $uri = '/api/admin/folders/'.$folder.'/translations/fr';

        // The changes of FolderManager::checkTranslation(), other keys ignored.
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::EDITOR, ['name' => 'Dossier', 'foo' => 'bar'], contentType: 'application/merge-patch+json')->toArray();
        self::assertSame(['folders/'.$folder.'/translations/fr/name' => ['from' => null, 'to' => 'Dossier']], $result['changes']);

        $item = $this->send('PATCH', $uri, Persona::EDITOR, ['name' => 'Dossier'], contentType: 'application/merge-patch+json')->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('/api/admin/folders/'.$folder, $item['@id']);
        self::assertContains(['locale' => 'fr', 'name' => 'Dossier'], $item['translations']);

        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => 'Classeur'], contentType: 'application/merge-patch+json');
        self::assertResponseStatusCodeSame(200);

        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => str_repeat('a', 251)], contentType: 'application/merge-patch+json');
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // In the default locale, the folder name follows the label of an unlocked folder: a planned change too.
        $default = '/api/admin/folders/'.$folder.'/translations/en';
        $result = $this->send('PATCH', $default.'?dryRun=1', Persona::EDITOR, ['name' => $this->token.' Renamed'], contentType: 'application/merge-patch+json')->toArray();
        self::assertSame([
            'folders/'.$folder.'/translations/en/name' => ['from' => null, 'to' => $this->token.' Renamed'],
            'folders/'.$folder.'/folderName' => ['from' => $this->token.'-translated', 'to' => $this->token.'-renamed'],
        ], $result['changes']);
        $item = $this->send('PATCH', $default, Persona::EDITOR, ['name' => $this->token.' Renamed'], contentType: 'application/merge-patch+json')->toArray();
        self::assertSame($this->token.'-renamed', $item['folderName']);

        // Not deletable: no DELETE operation.
        self::assertContains($this->send('DELETE', $uri, Persona::EDITOR)->getStatusCode(), [404, 405]);
    }

    public function testDocumentFoldersAreReplaced(): void
    {
        $kept = $this->createFolder('kept');
        $added = $this->createFolder('added');
        $document = $this->createDocument([$kept]);
        $uri = '/api/admin/documents/'.$document.'/folders';

        $result = $this->send('PUT', $uri.'?dryRun=1', Persona::EDITOR, ['folders' => [$added]])->toArray();
        self::assertNotEmpty($result['changes']);

        $item = $this->send('PUT', $uri, Persona::EDITOR, ['folders' => [$added, $added]])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$added], array_column($item['folders'], 'id'));

        $this->send('PUT', $uri, Persona::EDITOR, ['folders' => [999999999]]);
        self::assertProblemJson(404);
        $this->send('PUT', $uri, Persona::EDITOR, ['folders' => ['x']]);
        self::assertProblemJson(422);
        $this->send('PUT', $uri, Persona::BACKEND_MINIMAL, ['folders' => []]);
        self::assertProblemJson(404);

        $this->send('PUT', $uri, Persona::EDITOR, ['folders' => []]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM documents_folders WHERE document_id = ?', [$document]));
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false, ?string $contentType = null): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = $contentType ?? ('PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json');
        }

        return self::createClient()->request($method, $uri, $options);
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function folderId(string $name): ?int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM folders WHERE folder_name = ?', [$this->token.'-'.$name]);

        return false === $id ? null : (int) $id;
    }

    private function createFolder(string $name, ?int $parent = null, bool $locked = false): int
    {
        $em = $this->em();
        $folder = (new Folder())->setFolderName($this->token.'-'.$name);
        $folder->setLocked($locked);
        if (null !== $parent) {
            $folder->setParent($em->find(Folder::class, $parent));
        }
        $em->persist($folder);
        $em->flush();

        return (int) $folder->getId();
    }

    /**
     * @param list<int> $folders
     */
    private function createDocument(array $folders): int
    {
        $em = $this->em();
        $document = (new Document())->setFilename($this->token.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $em->persist($document);
        foreach ($folders as $folder) {
            $em->find(Folder::class, $folder)?->addDocument($document);
        }
        $em->flush();
        $this->documents[] = (int) $document->getId();

        return (int) $document->getId();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
