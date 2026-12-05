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
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/folders[/{id}]` (FolderVoter::READ) and `GET /api/admin/tags[/{id}]`
 * (TagVoter::READ).
 */
final class FoldersTagsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $folders = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apifolder'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM folders WHERE id IN (:ids)', ['ids' => [0, ...array_reverse($this->folders)]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testRolesAreRequired(): void
    {
        $folder = $this->createFolder('access');
        $tagId = $this->tagId('backend');
        $secret = self::personaApiToken(Persona::USER_MANAGER)['secret'];

        foreach (['/api/admin/folders', '/api/admin/tags'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertProblemJson(403);
        }
        foreach (['/api/admin/folders/'.$folder->getId(), '/api/admin/tags/'.$tagId] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
    }

    public function testFolders(): void
    {
        $parent = $this->createFolder('parent', name: 'Parent folder');
        $child = $this->createFolder('child', $parent);

        $collection = $this->get('/api/admin/folders?search='.$this->token, Persona::EDITOR);
        self::assertSame([$parent->getId(), $child->getId()], array_column($collection['hydra:member'], 'id'));
        $member = $collection['hydra:member'][0];
        self::assertSame([
            '@id', '@type', 'id', 'folderName', 'name', 'color', 'visible', 'locked', 'position', 'parent',
            'translations', 'createdAt', 'updatedAt',
        ], array_keys($member));
        self::assertSame('Parent folder', $member['name']);
        self::assertSame([['locale' => 'en', 'name' => 'Parent folder']], $member['translations']);

        self::assertSame([$child->getId()], array_column($this->get('/api/admin/folders?parent='.$parent->getId(), Persona::EDITOR)['hydra:member'], 'id'));

        $item = $this->get('/api/admin/folders/'.$child->getId(), Persona::EDITOR_CHROOTED);
        self::assertSame($parent->getId(), $item['parent']);
        self::assertSame($this->token.'-child', $item['name']);
    }

    public function testTags(): void
    {
        $themesId = $this->tagId('themes');

        $collection = $this->get('/api/admin/tags?parent='.$themesId.'&order[tagName]=asc', Persona::EDITOR);
        self::assertSame(['api', 'backend', 'devops', 'frontend'], array_column($collection['hydra:member'], 'tagName'));
        $member = $collection['hydra:member'][0];
        self::assertSame([
            '@id', '@type', 'id', 'tagName', 'name', 'color', 'visible', 'locked', 'position', 'parent',
            'childrenOrder', 'childrenOrderDirection', 'translations', 'createdAt', 'updatedAt',
        ], array_keys($member));
        self::assertSame($themesId, $member['parent']);
        // Documents of translations are only read on the item.
        self::assertSame(['en', 'fr'], array_column($member['translations'], 'locale'));
        self::assertNull($member['translations'][0]['documents']);

        self::assertSame(['devops'], array_column($this->get('/api/admin/tags?search=DevOps', Persona::EDITOR)['hydra:member'], 'tagName'));

        $item = $this->get('/api/admin/tags/'.$this->tagId('api'), Persona::EDITOR);
        self::assertSame(['id', 'locale', 'name', 'description', 'documents'], array_keys($item['translations'][1]));
        self::assertSame('API', $item['translations'][1]['name']);
        self::assertSame([], $item['translations'][0]['documents']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'folder parent' => ['/api/admin/folders?parent=abc'];
        yield 'folder order' => ['/api/admin/folders?order[color]=asc'];
        yield 'tag parent' => ['/api/admin/tags?parent=abc'];
        yield 'tag order' => ['/api/admin/tags?order[tagName]=sideways'];
    }

    /**
     * @dataProvider invalidFilterProvider
     */
    public function testInvalidFilterIs400(string $uri): void
    {
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);

        self::assertProblemJson(400);
    }

    public function testUnknownItemIs404(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach (['/api/admin/folders/', '/api/admin/tags/'] as $prefix) {
            foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
                self::createClient()->request('GET', $prefix.$id, ['auth_bearer' => $secret]);
                self::assertProblemJson(404);
            }
        }
        // An unknown parent lists nothing (folders and tags are not chrooted).
        self::assertSame(0, $this->get('/api/admin/tags?parent='.\PHP_INT_MAX, Persona::EDITOR)['hydra:totalItems']);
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

    private function createFolder(string $folderName, ?Folder $parent = null, ?string $name = null): Folder
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $folder = (new Folder())->setFolderName($this->token.'-'.$folderName);
        if (null !== $parent) {
            $folder->setParent($em->find(Folder::class, $parent->getId()));
        }
        $em->persist($folder);
        if (null !== $name) {
            $translation = $em->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
            self::assertInstanceOf(Translation::class, $translation);
            $em->persist((new FolderTranslation($folder, $translation))->setName($name));
        }
        $em->flush();
        $this->folders[] = (int) $folder->getId();

        return $folder;
    }

    private function tagId(string $tagName): int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$tagName]);
        self::assertNotFalse($id, $tagName.' tag is missing: load fixtures first.');

        return (int) $id;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
