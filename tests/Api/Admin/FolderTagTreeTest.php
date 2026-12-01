<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/folders/tree`, `GET /api/admin/folders/{id}/tree`, `GET /api/admin/tags/tree`
 * and `GET /api/admin/tags/{id}/tree`: nested folders and tags with their children count, down
 * to `depth`, at most `childrenPerPage` per level, `childrenNext` linking the children listing.
 */
final class FolderTagTreeTest extends ApiTestCase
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
        $this->token = 'apitree'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM folders WHERE id IN (:ids)', ['ids' => [0, ...array_reverse($this->folders)]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        $themesId = $this->tagId('themes');
        foreach (['/api/admin/folders/tree', '/api/admin/tags/tree', '/api/admin/tags/'.$themesId.'/tree'] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testRolesAreRequired(): void
    {
        $folder = $this->createFolder('access');
        $secret = self::personaApiToken(Persona::USER_MANAGER)['secret'];

        foreach (['/api/admin/folders/tree', '/api/admin/tags/tree'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertProblemJson(403);
        }
        // READ refused: the item is not revealed.
        foreach (['/api/admin/folders/'.$folder->getId().'/tree', '/api/admin/tags/'.$this->tagId('themes').'/tree'] as $uri) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
    }

    public function testUnknownItemIs404(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach (['folders', 'tags'] as $resource) {
            foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
                self::createClient()->request('GET', '/api/admin/'.$resource.'/'.$id.'/tree', ['auth_bearer' => $secret]);
                self::assertProblemJson(404);
            }
        }
    }

    public function testTagTree(): void
    {
        $themesId = $this->tagId('themes');
        $childIds = $this->tagChildIds($themesId);

        $themes = $this->get('/api/admin/tags/'.$themesId.'/tree', Persona::EDITOR_CHROOTED);

        self::assertSame([
            '@context', '@id', '@type', 'id', 'tagName', 'name', 'color', 'visible', 'locked', 'position',
            'childrenCount', 'children', 'childrenNext',
        ], array_keys($themes));
        self::assertSame('/api/admin/tags/'.$themesId.'/tree', $themes['@id']);
        self::assertSame('themes', $themes['tagName']);
        self::assertSame(4, $themes['childrenCount']);
        self::assertSame($childIds, array_column($themes['children'], 'id'));
        self::assertNull($themes['childrenNext']);
        $child = $themes['children'][0];
        self::assertSame('/api/admin/tags/'.$child['id'].'/tree', $child['@id']);
        self::assertSame(0, $child['childrenCount']);
        self::assertNull($child['children']);
        self::assertNull($child['childrenNext']);

        $root = $this->get('/api/admin/tags/tree?depth=0', Persona::EDITOR);
        self::assertContains($themesId, array_column($root['hydra:member'], 'id'));
        self::assertNotContains($childIds[0], array_column($root['hydra:member'], 'id'));
        $member = $root['hydra:member'][array_search($themesId, array_column($root['hydra:member'], 'id'), true)];
        self::assertNull($member['children']);
        self::assertSame(4, $member['childrenCount']);
        // Depth reached: the children listing is linked.
        self::assertSame($this->childrenNext('tags', $themesId, 1, 50), $member['childrenNext']);
    }

    /**
     * A partial level links the next page of the children listing, sorted by position as the
     * tree: following the pages lists every child once.
     */
    public function testWideLevelIsPaginated(): void
    {
        $themesId = $this->tagId('themes');
        $childIds = $this->tagChildIds($themesId);

        $themes = $this->get('/api/admin/tags/'.$themesId.'/tree?childrenPerPage=3', Persona::EDITOR);

        self::assertSame(\array_slice($childIds, 0, 3), array_column($themes['children'], 'id'));
        self::assertSame($this->childrenNext('tags', $themesId, 2, 3), $themes['childrenNext']);
        $page = $this->get($themes['childrenNext'], Persona::EDITOR);
        self::assertSame(4, $page['hydra:totalItems']);
        self::assertSame(\array_slice($childIds, 3), array_column($page['hydra:member'], 'id'));
    }

    public function testFolderTree(): void
    {
        $parent = $this->createFolder('parent', position: 1);
        $second = $this->createFolder('second', $parent, position: 2);
        $first = $this->createFolder('first', $parent, position: 1);
        $grandChild = $this->createFolder('grandchild', $first);

        $tree = $this->get('/api/admin/folders/'.$parent->getId().'/tree?depth=2', Persona::EDITOR_CHROOTED);

        self::assertSame([
            '@context', '@id', '@type', 'id', 'folderName', 'name', 'color', 'visible', 'locked', 'position',
            'childrenCount', 'children', 'childrenNext',
        ], array_keys($tree));
        self::assertSame('/api/admin/folders/'.$parent->getId().'/tree', $tree['@id']);
        self::assertSame(2, $tree['childrenCount']);
        self::assertSame([$first->getId(), $second->getId()], array_column($tree['children'], 'id'));
        self::assertSame([$grandChild->getId()], array_column($tree['children'][0]['children'], 'id'));
        self::assertSame([], $tree['children'][1]['children']);

        $tree = $this->get('/api/admin/folders/'.$parent->getId().'/tree', Persona::EDITOR);
        self::assertNull($tree['children'][0]['children']);
        self::assertSame(1, $tree['children'][0]['childrenCount']);
        self::assertSame($this->childrenNext('folders', (int) $first->getId(), 1, 50), $tree['children'][0]['childrenNext']);
        self::assertSame([$grandChild->getId()], array_column($this->get($tree['children'][0]['childrenNext'], Persona::EDITOR)['hydra:member'], 'id'));

        $root = $this->get('/api/admin/folders/tree?depth=0&itemsPerPage=100', Persona::EDITOR);
        self::assertContains($parent->getId(), array_column($root['hydra:member'], 'id'));
        self::assertNotContains($first->getId(), array_column($root['hydra:member'], 'id'));
    }

    public function testInvalidParametersAre400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $themesId = $this->tagId('themes');
        foreach (['/api/admin/folders/tree', '/api/admin/tags/tree', '/api/admin/tags/'.$themesId.'/tree'] as $uri) {
            foreach (['depth=abc', 'depth=-1', 'depth=01', 'depth[]=1', 'childrenPerPage=0', 'childrenPerPage=101', 'childrenPerPage=1.5'] as $query) {
                self::createClient()->request('GET', $uri.'?'.$query, ['auth_bearer' => $secret]);
                self::assertProblemJson(400);
            }
        }
    }

    /**
     * A tree larger than `roadiz_api.admin.tree_max_nodes` (lowered in the test environment) is
     * refused before its items are loaded.
     */
    public function testTooLargeTreeIs422(): void
    {
        $max = self::getContainer()->getParameter('roadiz_api.admin.tree_max_nodes');
        self::assertIsInt($max);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $parent = $this->createFolder('wide');
        $folders = [];
        for ($i = 0; $i < $max; ++$i) {
            $folders[] = $folder = (new Folder())->setFolderName($this->token.'-wide-'.$i)->setParent($em->find(Folder::class, $parent->getId()));
            $em->persist($folder);
        }
        $em->flush();
        $this->folders = [...$this->folders, ...array_map(fn (Folder $folder) => (int) $folder->getId(), $folders)];

        self::createClient()->request('GET', '/api/admin/folders/'.$parent->getId().'/tree', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        $problem = self::assertProblemJson(422);
        self::assertStringContainsString((string) $max, (string) ($problem['detail'] ?? ''));

        // The bound counts loaded children only.
        $tree = $this->get('/api/admin/folders/'.$parent->getId().'/tree?childrenPerPage=10', Persona::EDITOR);
        self::assertCount(10, $tree['children']);
        self::assertSame($max, $tree['childrenCount']);
    }

    private function childrenNext(string $resource, int $parentId, int $page, int $perPage): string
    {
        return '/api/admin/'.$resource.'?'.http_build_query(['parent' => $parentId, 'order' => ['position' => 'asc'], 'page' => $page, 'itemsPerPage' => $perPage]);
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
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        return $response->toArray();
    }

    private function createFolder(string $folderName, ?Folder $parent = null, float $position = 0.0): Folder
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $folder = (new Folder())->setFolderName($this->token.'-'.$folderName);
        $folder->setPosition($position);
        if (null !== $parent) {
            $folder->setParent($em->find(Folder::class, $parent->getId()));
        }
        $em->persist($folder);
        $em->flush();
        $this->folders[] = (int) $folder->getId();

        return $folder;
    }

    /**
     * @return list<int> ids of the children of the tag, in tree order
     */
    private function tagChildIds(int $tagId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM tags WHERE parent_tag_id = ? ORDER BY position, id', [$tagId]));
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
