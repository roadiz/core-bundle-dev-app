<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use Zenstruck\Foundry\Test\Factories;

/**
 * Navigation helpers of a back-office client: node `ancestors`, the `container` filter of
 * `/api/admin/nodes`, `/api/admin/node_types/{name}/parents` and the `page` of usage items.
 */
final class NodesNavigationTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testAncestorsStopAtTheChroot(): void
    {
        $uri = '/api/admin/nodes/'.$this->nodeId('page-level-4');

        $node = $this->get($uri, Persona::EDITOR);
        self::assertSame(['page-level-1', 'page-level-2', 'page-level-3'], array_column($node['ancestors'], 'nodeName'));
        self::assertSame([
            'id' => $this->nodeId('page-level-1'),
            'nodeName' => 'page-level-1',
            'nodeType' => 'Page',
            'title' => 'Page level 1',
            'titleLocale' => 'en',
        ], $node['ancestors'][0]);

        // The chroot (page-level-2) is the first readable ancestor.
        self::assertSame(['page-level-2', 'page-level-3'], array_column($this->get($uri, Persona::EDITOR_CHROOTED)['ancestors'], 'nodeName'));
        self::assertSame([], $this->get('/api/admin/nodes/'.$this->nodeId('page-level-1'), Persona::EDITOR)['ancestors']);

        $locale = (string) $this->connection()->fetchOne('SELECT locale FROM translations ORDER BY id LIMIT 1');
        self::assertCount(3, $this->get($uri.'?locale='.$locale, Persona::EDITOR)['ancestors']);
        // The language used is given: these ancestors have no French title.
        self::assertSame(['en', 'en', 'en'], array_column($this->get($uri.'?locale=fr', Persona::EDITOR)['ancestors'], 'titleLocale'));
        self::createClient()->request('GET', $uri.'?locale=xx', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testContainerFilter(): void
    {
        $connection = $this->connection();
        foreach (['true' => 1, 'false' => 0] as $value => $flag) {
            $ids = array_map(intval(...), $connection->fetchFirstColumn(
                'SELECT id FROM nodes WHERE status <= 40 AND hide_children = ? ORDER BY id',
                [$flag],
            ));
            self::assertNotEmpty($ids);

            $collection = $this->get('/api/admin/nodes?itemsPerPage=50&container='.$value, Persona::SUPERADMIN);

            self::assertSame(\count($ids), $collection['hydra:totalItems']);
            self::assertSame(\array_slice($ids, 0, 50), array_column($collection['hydra:member'], 'id'));
            self::assertNull($collection['hydra:member'][0]['ancestors']);
        }
    }

    public function testNodeTypeParents(): void
    {
        $parents = $this->get('/api/admin/node_types/BasicBlock/parents', Persona::SUPERADMIN);
        self::assertSame('BasicBlock', $parents['name']);
        self::assertSame(['Article', 'Fields', 'GroupBlock', 'Page', 'SharedBlocks'], $parents['parents']);
        self::assertTrue($parents['root']);

        self::assertSame(['Menu'], $this->get('/api/admin/node_types/Menu/parents', Persona::SUPERADMIN)['parents']);
        // Menu proposes ArticleContainer and Fields in its field, but its allowedChildren do not list them.
        self::assertSame(['Menu'], $this->get('/api/admin/node_types/Page/parents', Persona::SUPERADMIN)['parents']);
        self::assertSame([], $this->get('/api/admin/node_types/ArticleContainer/parents', Persona::SUPERADMIN)['parents']);
        // Root creation is a write: refused to read-only tokens, and to chrooted users.
        self::assertFalse($this->get('/api/admin/node_types/BasicBlock/parents', Persona::SUPERADMIN, true)['root']);
        self::assertFalse($this->get('/api/admin/node_types/BasicBlock/parents', Persona::EDITOR_CHROOTED)['root']);

        $client = self::createClient();
        $client->request('GET', '/api/admin/node_types/Unknown/parents', ['auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret']]);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/api/admin/node_types/BasicBlock/parents', ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The alias block of the home page references the hero block: its page is the home page.
     */
    public function testUsageItemsHaveTheirPage(): void
    {
        $heroBlock = (int) $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', ['Hero block']);
        $aliasBlock = (int) $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', ['Hero alias block']);

        $usage = $this->get('/api/admin/nodes/'.$heroBlock.'/usage?group=nodes', Persona::SUPERADMIN);

        self::assertSame([[
            'node' => $aliasBlock,
            'nodeName' => $this->connection()->fetchOne('SELECT node_name FROM nodes WHERE id = ?', [$aliasBlock]),
            'title' => 'Hero alias block',
            'field' => 'block',
            'page' => $this->nodeId('page-level-1'),
        ]], $usage['groups'][0]['items']);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona, bool $readOnly = false): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function nodeId(string $nodeName): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [$nodeName]);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
