<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/nodes/{id}/children` and `POST /api/admin/nodes` (NodeCreator): the parent is read as the node
 * item (404 outside the chroot), then CREATE (CREATE_AT_ROOT at the root) is voted.
 * `PATCH /api/admin/nodes/{id}` (NodeUpdater): EDIT_CONTENT, then a right per changed setting.
 */
final class NodeWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testEditorCreatesUnderParentAndAtRoot(): void
    {
        $parent = $this->createNode();

        $node = $this->post('/api/admin/nodes/'.$parent.'/children', Persona::EDITOR, [
            'nodeType' => 'Page',
            'locale' => $this->defaultTranslation()->getLocale(),
            'title' => 'API created page',
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Page', $parent, 'API created page'], [$node['nodeType'], $node['parent'], $node['sources'][0]['title'] ?? null]);
        self::assertSame([$node['id']], $this->children($parent));

        $root = $this->post('/api/admin/nodes', Persona::EDITOR, ['nodeType' => 'Page']);
        self::assertResponseStatusCodeSame(201);
        self::assertNull($root['parent']);
    }

    public function testChrootedEditorIsLimitedToItsChroot(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $outside = $this->createNode();
        $outsideSibling = $this->createNode();

        $this->post('/api/admin/nodes/'.$outside.'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertProblemJson(404);
        $this->post('/api/admin/nodes', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertProblemJson(403);
        // A sibling outside the chroot is not revealed either.
        $this->post('/api/admin/nodes/'.$chroot->getId().'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page', 'placement' => ['position' => 'after', 'sibling' => $outsideSibling]]);
        self::assertProblemJson(404);
        self::assertSame([], $this->children($outside));

        $this->post('/api/admin/nodes/'.$chroot->getId().'/children', Persona::EDITOR_CHROOTED, ['nodeType' => 'Page']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $parent = $this->createNode();

        $this->post('/api/admin/nodes/'.$parent.'/children', Persona::EDITOR, ['nodeType' => 'Page'], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->post('/api/admin/nodes/'.$parent.'/children?dryRun=1', Persona::EDITOR, ['nodeType' => 'Page'], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => [], 'warnings' => []], $result);
        self::assertSame([], $this->children($parent));

        // A dry run reports violations as the real request.
        $this->post('/api/admin/nodes/'.$parent.'/children?dryRun=1', Persona::EDITOR, ['nodeType' => 'Unknown'], readOnly: true);
        self::assertProblemJson(422);
    }

    public function testInvalidCreationsAreViolations(): void
    {
        $parent = $this->createNode();
        $menu = $this->createNode(nodeType: 'Menu');
        $stranger = $this->createNode();

        foreach ([
            'nodeType' => [$parent, ['nodeType' => 'Unknown']],
            'locale' => [$parent, ['nodeType' => 'Page', 'locale' => 'xx']],
            // Menu allows Menu, MenuLink and Page children only.
            'nodeType ' => [$menu, ['nodeType' => 'Neutral']],
            'placement.sibling' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'before', 'sibling' => $stranger]]],
            'placement.sibling ' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'after']]],
            'placement.position' => [$parent, ['nodeType' => 'Page', 'placement' => ['position' => 'middle']]],
        ] as $path => [$under, $body]) {
            $problem = $this->post('/api/admin/nodes/'.$under.'/children', Persona::EDITOR, $body);
            self::assertProblemJson(422);
            self::assertSame([trim($path)], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertSame([], $this->children($parent));
        self::assertSame([], $this->children($menu));
    }

    /**
     * Neutral nodes are hidden by default (nodesVisibleByDefault): another visibility needs the status right.
     */
    public function testNodeTypeVisibilityByDefault(): void
    {
        $parent = $this->createNode();
        $uri = '/api/admin/nodes/'.$parent.'/children';

        self::assertFalse($this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral'])['visible']);
        self::assertFalse($this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral', 'visible' => false])['visible']);
        self::assertTrue($this->post($uri, Persona::EDITOR, ['nodeType' => 'Page'])['visible']);
        $this->post($uri, Persona::EDITOR, ['nodeType' => 'Neutral', 'visible' => true]);
        self::assertProblemJson(403);
        $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'locked' => true]);
        self::assertProblemJson(403);

        $shown = $this->post($uri, Persona::PUBLISHER, ['nodeType' => 'Neutral', 'visible' => true, 'locked' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([true, true], [$shown['visible'], $shown['locked']]);
    }

    public function testPlacementBeforeAndAfterASibling(): void
    {
        $parent = $this->createNode();
        $a = $this->createNode($parent);
        $b = $this->createNode($parent);
        $uri = '/api/admin/nodes/'.$parent.'/children';

        $afterA = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'after', 'sibling' => $a]])['id'];
        $beforeA = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'before', 'sibling' => $a]])['id'];
        $first = $this->post($uri, Persona::EDITOR, ['nodeType' => 'Page', 'placement' => ['position' => 'first']])['id'];

        self::assertSame([$first, $beforeA, $a, $afterA, $b], $this->children($parent));
    }

    /**
     * The status right alone toggles visibility, not the TTL; only changed settings are voted.
     */
    public function testSettingsAreVotedPerChangedField(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node;
        $ttl = (int) $this->setting($node, 'ttl');

        $this->patch($uri, Persona::EDITOR, ['visible' => false]);
        self::assertProblemJson(403);
        // Unchanged, absent or null values are not voted; unknown properties are ignored.
        $same = $this->patch($uri, Persona::EDITOR, ['visible' => true, 'ttl' => null, 'unknown' => 1]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([true, $ttl], [$same['visible'], $same['ttl']]);

        self::assertFalse($this->patch($uri, Persona::PUBLISHER, ['visible' => false])['visible']);
        self::assertResponseStatusCodeSame(200);
        $this->patch($uri, Persona::PUBLISHER, ['visible' => true, 'ttl' => 5]);
        self::assertProblemJson(403);
        self::assertSame([0, $ttl], [(int) $this->setting($node, 'visible'), (int) $this->setting($node, 'ttl')]);

        $updated = $this->patch($uri, Persona::ADMIN, ['nodeName' => 'API Settings Node', 'dynamicNodeName' => false, 'ttl' => $ttl + 5, 'childrenOrder' => 'nodeName', 'childrenOrderDirection' => 'DESC']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['api-settings-node', false, $ttl + 5, 'nodeName', 'DESC'],
            [$updated['nodeName'], $updated['dynamicNodeName'], $updated['ttl'], $updated['childrenOrder'], $updated['childrenOrderDirection']],
        );
    }

    public function testChrootedEditorMayNotSetHome(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);

        $this->patch('/api/admin/nodes/'.$chroot->getId(), Persona::EDITOR_CHROOTED, ['home' => true]);
        self::assertProblemJson(403);
        $this->patch('/api/admin/nodes/'.$this->createNode(), Persona::EDITOR_CHROOTED, ['visible' => false]);
        self::assertProblemJson(404);
    }

    public function testInvalidSettingsAreViolations(): void
    {
        $node = $this->createNode();
        $other = $this->createNode();
        $otherName = (string) $this->setting($other, 'node_name');

        foreach ([
            'nodeName' => ['nodeName' => $otherName],
            'childrenOrder' => ['childrenOrder' => 'title'],
            'ttl' => ['ttl' => -1],
        ] as $path => $body) {
            $problem = $this->patch('/api/admin/nodes/'.$node, Persona::ADMIN, $body);
            self::assertProblemJson(422);
            self::assertSame([$path], array_column($problem['violations'], 'propertyPath'), $path);
        }
        self::assertNotSame($otherName, $this->setting($node, 'node_name'));
    }

    public function testSettingsReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/'.$node;

        $this->patch($uri, Persona::PUBLISHER, ['visible' => false], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->patch($uri.'?dryRun=1', Persona::PUBLISHER, ['visible' => false], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['changes' => ['nodes/'.$node.'/visible' => ['from' => true, 'to' => false]], 'warnings' => []], $result);
        // A dry run votes as the real request.
        $this->patch($uri.'?dryRun=1', Persona::PUBLISHER, ['ttl' => 5], readOnly: true);
        self::assertProblemJson(403);
        self::assertSame(1, (int) $this->setting($node, 'visible'));
    }

    public function testSettingsNeedMergePatch(): void
    {
        $response = self::createClient()->request('PATCH', '/api/admin/nodes/'.$this->createNode(), [
            'auth_bearer' => self::personaApiToken(Persona::PUBLISHER)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => '{"visible": false}',
        ]);
        self::assertSame(415, $response->getStatusCode());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $uri, Persona $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json'],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ])->toArray(false);
    }

    private function setting(int $node, string $column): mixed
    {
        return $this->connection()->fetchOne('SELECT '.$column.' FROM nodes WHERE id = ?', [$node]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $uri, Persona $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => (object) $body,
        ]);
        $result = $response->toArray(false);
        if (201 === $response->getStatusCode()) {
            $this->created[] = (int) $result['id'];
        }

        return $result;
    }

    /**
     * @return list<int> children ids by position
     */
    private function children(int $parentId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ? ORDER BY position', [$parentId]));
    }

    private function createNode(?int $parent = null, string $nodeType = 'Page'): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $this->defaultTranslation(),
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
