<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/tree`, `GET /api/admin/nodes/{id}/tree?depth=` and `GET /api/admin/nodes/{id}/children`:
 * nested readable nodes (chroot included, all statuses but deleted), their translations, children
 * count (readable children only), proposed child types, and the next page of partial children levels.
 */
final class NodeTreeTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testAuthenticationIsRequired(): void
    {
        $homeId = $this->nodeId('Page level 1');
        foreach (['/api/admin/tree', '/api/admin/nodes/'.$homeId.'/tree', '/api/admin/nodes/'.$homeId.'/children'] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testNodeAccessIsRequired(): void
    {
        $secret = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];

        self::createClient()->request('GET', '/api/admin/tree', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
        // READ refused: the node is not revealed.
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/tree', ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
        // Subject-less SEARCH vote first (ROLE_ACCESS_NODES), as `/api/admin/nodes?parent=`.
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/children', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
    }

    public function testReadOnlyTokenReads(): void
    {
        $secret = self::credential(CredentialPersona::TOKEN_READONLY);

        self::createClient()->request('GET', '/api/admin/tree?depth=0', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/tree', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/children', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
    }

    public function testRootTree(): void
    {
        $rootIds = $this->childIds(null);

        $response = self::createClient()->request('GET', '/api/admin/tree?depth=0', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $collection = $response->toArray();
        self::assertSame(\count($rootIds), $collection['hydra:totalItems']);
        self::assertSame($rootIds, array_column($collection['hydra:member'], 'id'));
        $home = $this->member($collection['hydra:member'], 'Page level 1');
        self::assertSame('/api/admin/nodes/'.$home['id'].'/tree', $home['@id']);
        self::assertNull($home['children']);
        self::assertSame(\count($this->childIds($home['id'])), $home['childrenCount']);
    }

    public function testNodeTree(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $homeId = $this->nodeId('Page level 1');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/tree', ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        $home = $response->toArray();
        self::assertSame([
            '@context', '@id', '@type', 'id', 'nodeName', 'nodeType', 'status', 'visible', 'position', 'sources',
            'childrenCount', 'proposedChildTypes', 'children', 'childrenNext',
        ], array_keys($home));
        self::assertSame('Page', $home['nodeType']);
        self::assertSame('published', $home['status']);
        self::assertSame([['@type' => 'AdminNodeSource', 'locale' => 'en', 'title' => 'Page level 1']], array_map(
            fn (array $source) => array_intersect_key($source, array_flip(['@type', 'locale', 'title'])),
            $home['sources'],
        ));
        // Default depth: the children of the node, not their own children.
        self::assertSame($this->childIds($homeId), array_column($home['children'], 'id'));
        self::assertSame(\count($home['children']), $home['childrenCount']);
        self::assertNull($home['childrenNext']);
        self::assertSame(['BasicBlock', 'GroupBlock', 'ArticleFeedBlock', 'AliasBlock'], $home['proposedChildTypes']);
        $pageLevel2 = $this->member($home['children'], 'Page level 2');
        self::assertSame('/api/admin/nodes/'.$pageLevel2['id'].'/tree', $pageLevel2['@id']);
        self::assertNull($pageLevel2['children']);
        self::assertSame(1, $pageLevel2['childrenCount']);
        // Depth reached: the children are linked, not loaded.
        self::assertSame('/api/admin/nodes/'.$pageLevel2['id'].'/children?page=1&itemsPerPage=50', $pageLevel2['childrenNext']);

        // Children hidden from the back-office tree are counted, not loaded, and linked.
        $articlesId = $this->nodeId('Articles container');
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$articlesId.'/tree', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $articles = $response->toArray();
        self::assertNull($articles['children']);
        self::assertSame(\count($this->childIds($articlesId)), $articles['childrenCount']);
        self::assertGreaterThan(0, $articles['childrenCount']);
        self::assertSame('/api/admin/nodes/'.$articlesId.'/children?page=1&itemsPerPage=50', $articles['childrenNext']);

        $response = self::createClient()->request('GET', $articles['childrenNext'], ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $page = $response->toArray();
        self::assertSame($this->childIds($articlesId), array_column($page['hydra:member'], 'id'));
        self::assertSame($articles['childrenCount'], $page['hydra:totalItems']);
    }

    /**
     * A level wider than `childrenPerPage` is truncated and links its next page: following the
     * pages lists every child once, in tree order.
     */
    public function testWideLevelIsPaginated(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $homeId = $this->nodeId('Page level 1');
        $childIds = $this->childIds($homeId);
        self::assertGreaterThan(3, \count($childIds));

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/tree?childrenPerPage=2', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $home = $response->toArray();
        self::assertSame(\array_slice($childIds, 0, 2), array_column($home['children'], 'id'));
        self::assertSame(\count($childIds), $home['childrenCount']);
        self::assertSame('/api/admin/nodes/'.$homeId.'/children?page=2&itemsPerPage=2', $home['childrenNext']);

        $ids = array_column($home['children'], 'id');
        for ($uri = $home['childrenNext']; null !== $uri; $uri = $page['hydra:view']['hydra:next'] ?? null) {
            $response = self::createClient()->request('GET', $uri, ['auth_bearer' => $secret]);
            self::assertResponseIsSuccessful();
            $page = $response->toArray();
            self::assertSame('/api/admin/nodes/'.$homeId.'/children', $page['@id']);
            self::assertSame(\count($childIds), $page['hydra:totalItems']);
            self::assertLessThanOrEqual(2, \count($page['hydra:member']));
            foreach ($page['hydra:member'] as $child) {
                // Children pages default to depth 0: grandchildren are linked, not loaded.
                self::assertNull($child['children']);
                self::assertSame(0 === $child['childrenCount'] ? null : '/api/admin/nodes/'.$child['id'].'/children?page=1&itemsPerPage=50', $child['childrenNext']);
            }
            $ids = [...$ids, ...array_column($page['hydra:member'], 'id')];
        }
        self::assertSame($childIds, $ids);

        // The cap applies to every level of a children page.
        $pageLevel2 = $this->nodeId('Page level 2');
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/children?itemsPerPage=50&depth=1&childrenPerPage=1', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $member = $this->member($response->toArray()['hydra:member'], 'Page level 2');
        self::assertSame($this->childIds($pageLevel2), array_column($member['children'], 'id'));
        self::assertNull($member['childrenNext']);
    }

    public function testLeafHasNoNextChildren(): void
    {
        $pageLevel5 = $this->nodeId('Page level 5');
        self::assertSame([], $this->childIds($pageLevel5));

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel5.'/tree?depth=0', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $leaf = $response->toArray();
        self::assertSame(0, $leaf['childrenCount']);
        self::assertNull($leaf['childrenNext']);
    }

    public function testDepth(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $pageLevel2 = $this->nodeId('Page level 2');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel2.'/tree?depth=0', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $tree = $response->toArray();
        self::assertSame('/api/admin/nodes/'.$pageLevel2.'/tree', $tree['@id']);
        self::assertSame('page-level-2', $tree['nodeName']);
        self::assertNull($tree['children']);
        self::assertSame(1, $tree['childrenCount']);

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel2.'/tree?depth=10', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        self::assertSame(['page-level-3', 'page-level-4', 'page-level-5'], $this->chain($response->toArray()));
    }

    /**
     * A chrooted user reads the tree of its chroot only: not the root tree (READ_AT_ROOT), not
     * the tree of a node outside its chroot.
     */
    public function testChrootedTreeStaysInsideChroot(): void
    {
        $chrooted = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];

        self::createClient()->request('GET', '/api/admin/tree', ['auth_bearer' => $chrooted]);
        self::assertProblemJson(403);
        foreach ([(string) $this->nodeId('Page level 1'), (string) \PHP_INT_MAX, 'abc'] as $id) {
            self::createClient()->request('GET', '/api/admin/nodes/'.$id.'/tree', ['auth_bearer' => $chrooted]);
            self::assertProblemJson(404);
            self::createClient()->request('GET', '/api/admin/nodes/'.$id.'/children', ['auth_bearer' => $chrooted]);
            self::assertProblemJson(404);
        }

        $pageLevel2 = $this->nodeId('Page level 2');
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel2.'/children', ['auth_bearer' => $chrooted]);
        self::assertResponseIsSuccessful();
        self::assertSame($this->childIds($pageLevel2), array_column($response->toArray()['hydra:member'], 'id'));

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 2').'/tree?depth=5', ['auth_bearer' => $chrooted]);
        self::assertResponseIsSuccessful();
        self::assertSame(['page-level-3', 'page-level-4', 'page-level-5'], $this->chain($response->toArray()));
        self::assertStringNotContainsString('page-level-1', (string) self::getClient()->getResponse()->getContent());
    }

    /**
     * Back-office parity: unpublished and invisible nodes are listed with their status, deleted
     * nodes are neither listed nor counted.
     */
    public function testUnpublishedHiddenAndDeletedChildren(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $hero = $em->find(Node::class, $this->nodeId('Hero block'));
        $feed = $em->find(Node::class, $this->nodeId('Latest news'));
        self::assertInstanceOf(Node::class, $hero);
        self::assertInstanceOf(Node::class, $feed);
        $hero->setStatus(NodeStatus::DELETED);
        $feed->setStatus(NodeStatus::DRAFT);
        $feed->setVisible(false);
        $em->flush();

        try {
            $homeId = $this->nodeId('Page level 1');
            $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/tree', [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            ]);

            self::assertResponseIsSuccessful();
            $tree = $response->toArray();
            $childIds = array_column($tree['children'], 'id');
            self::assertNotContains($hero->getId(), $childIds);
            self::assertSame(\count($childIds), $tree['childrenCount']);
            $draft = $this->member($tree['children'], 'Latest news');
            self::assertSame('draft', $draft['status']);
            self::assertFalse($draft['visible']);
        } finally {
            // The client rebooted the kernel: the entities above are no longer managed.
            $this->connection()->executeStatement('UPDATE nodes SET status = ?, visible = 1 WHERE id IN (?, ?)', [
                NodeStatus::PUBLISHED->value, $hero->getId(), $feed->getId(),
            ]);
        }
    }

    /**
     * Children and children counts are restricted to the actor's scope in the query: a child
     * outside the scope is neither returned nor counted.
     */
    public function testChildrenOutsideScopeAreNeitherListedNorCounted(): void
    {
        $repository = self::getContainer()->get(AdminNodeRepository::class);
        $homeId = $this->nodeId('Page level 1');
        $pageLevel2 = $this->nodeId('Page level 2');
        $hero = $this->nodeId('Hero block');

        self::assertSame([$homeId => 1], $repository->countChildren([$homeId], [$pageLevel2]));
        self::assertSame([$pageLevel2], array_map(fn (Node $node) => $node->getId(), $repository->findChildren([$homeId], [$pageLevel2], 50)));
        self::assertSame([], $repository->countChildren([$homeId], [$hero + 100000]));
        self::assertSame([], $repository->findChildren([$homeId], [$hero + 100000], 50));
        self::assertGreaterThan(1, $repository->countChildren([$homeId], null)[$homeId]);
    }

    /**
     * At most `$perParent` children per parent, the first ones in tree order, in one query for
     * all the parents.
     */
    public function testChildrenAreCappedPerParent(): void
    {
        $repository = self::getContainer()->get(AdminNodeRepository::class);
        $homeId = $this->nodeId('Page level 1');
        $pageLevel2 = $this->nodeId('Page level 2');

        $ids = array_map(fn (Node $node) => $node->getId(), $repository->findChildren([$homeId, $pageLevel2], null, 2));

        self::assertEqualsCanonicalizing([...\array_slice($this->childIds($homeId), 0, 2), ...$this->childIds($pageLevel2)], $ids);
        self::assertSame(\array_slice($this->childIds($homeId), 0, 2), array_values(array_intersect($ids, $this->childIds($homeId))));
    }

    /**
     * Proposed child types: defaults of the node-type `children-nodes` fields, then the node stack types.
     */
    public function testStackTypesAreProposed(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $pageLevel5 = $em->find(Node::class, $this->nodeId('Page level 5'));
        self::assertInstanceOf(Node::class, $pageLevel5);
        $em->persist(new StackType($pageLevel5, 'Article'));
        $em->flush();

        try {
            $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel5->getId().'/tree', [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            ]);

            self::assertResponseIsSuccessful();
            self::assertSame(['BasicBlock', 'GroupBlock', 'ArticleFeedBlock', 'AliasBlock', 'Article'], $response->toArray()['proposedChildTypes']);
        } finally {
            $this->connection()->executeStatement('DELETE FROM stack_types WHERE node_id = ?', [$pageLevel5->getId()]);
        }
    }

    public function testRootTreeIsPaginated(): void
    {
        $rootIds = $this->childIds(null);

        $response = self::createClient()->request('GET', '/api/admin/tree?itemsPerPage=1&page=2&depth=0', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame(\count($rootIds), $collection['hydra:totalItems']);
        self::assertSame([$rootIds[1]], array_column($collection['hydra:member'], 'id'));
        self::assertSame('/api/admin/tree?depth=0&itemsPerPage=1&page=3', $collection['hydra:view']['hydra:next']);
    }

    public function testInvalidDepthIs400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach (['abc', '-1', '1.5', '01'] as $depth) {
            self::createClient()->request('GET', '/api/admin/tree?depth='.$depth, ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/tree?depth[]=1', ['auth_bearer' => $secret]);
        self::assertProblemJson(400);
    }

    public function testInvalidChildrenPerPageIs400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $homeId = $this->nodeId('Page level 1');
        foreach (['/api/admin/tree', '/api/admin/nodes/'.$homeId.'/tree', '/api/admin/nodes/'.$homeId.'/children'] as $uri) {
            foreach (['0', '101', 'abc', '1.5', '-1'] as $value) {
                self::createClient()->request('GET', $uri.'?childrenPerPage='.$value, ['auth_bearer' => $secret]);
                self::assertProblemJson(400);
            }
            self::createClient()->request('GET', $uri.'?childrenPerPage[]=1', ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }
        self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/children?depth=-1', ['auth_bearer' => $secret]);
        self::assertProblemJson(400);
    }

    /**
     * A tree larger than `roadiz_api.admin.tree_max_nodes` (lowered in the test environment) is
     * refused before its nodes are loaded.
     */
    public function testTooLargeTreeIs422(): void
    {
        $max = self::getContainer()->getParameter('roadiz_api.admin.tree_max_nodes');
        self::assertIsInt($max);
        self::assertGreaterThan($max, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nodes'));

        self::createClient()->request('GET', '/api/admin/tree?depth=100', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        $problem = self::assertProblemJson(422);
        self::assertStringContainsString((string) $max, (string) ($problem['detail'] ?? ''));

        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/children?depth=100', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertProblemJson(422);
    }

    /**
     * The bound counts at most `childrenPerPage` children per node: wide levels no longer make
     * the tree too large.
     */
    public function testBoundCountsLoadedChildrenOnly(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/tree?depth=100&childrenPerPage=1', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $home = $this->member($response->toArray()['hydra:member'], 'Page level 1');
        self::assertCount(1, $home['children']);
        self::assertGreaterThan(1, $home['childrenCount']);
        self::assertNotNull($home['childrenNext']);
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return list<string> node names of the first descendants, level by level
     */
    private function chain(array $tree): array
    {
        $names = [];
        while (\is_array($tree['children'] ?? null) && [] !== $tree['children']) {
            $tree = $tree['children'][0];
            $names[] = $tree['nodeName'];
        }

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $members
     *
     * @return array<string, mixed>
     */
    private function member(array $members, string $title): array
    {
        foreach ($members as $member) {
            if ($title === ($member['sources'][0]['title'] ?? null)) {
                return $member;
            }
        }
        self::fail($title.' is missing.');
    }

    /**
     * Ids of the children (root nodes when null) that are not deleted, in tree order.
     *
     * @return list<int>
     */
    private function childIds(?int $parentId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn(
            'SELECT id FROM nodes WHERE status <= 40 AND '.(null === $parentId ? 'parent_node_id IS NULL' : 'parent_node_id = ?').' ORDER BY position, id',
            null === $parentId ? [] : [$parentId],
        ));
    }

    /**
     * Node id by its node-source title (fixture node names are generated, except pages').
     */
    private function nodeId(string $title): int
    {
        $id = $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', [$title]);
        self::assertNotFalse($id, $title.' node is missing: load fixtures first.');

        return (int) $id;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
