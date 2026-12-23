<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes/{id}/export?depth=&locale[]=`: a node and its readable descendants (chroot,
 * deleted excluded, stacks included), each as the node item, nested in `children`.
 */
final class NodeExportTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testAuthenticationIsRequired(): void
    {
        $uri = '/api/admin/nodes/'.$this->nodeId('Page level 1').'/export';
        self::createClient()->request('GET', $uri);
        self::assertProblemJson(401);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
        self::assertProblemJson(401);
    }

    public function testNodeAccessIsRequired(): void
    {
        // READ refused: the node is not revealed.
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/export', [
            'auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'],
        ]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenReads(): void
    {
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'/export', [
            'auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY),
        ]);
        self::assertResponseIsSuccessful();
    }

    /**
     * Each exported node is the node item (same content, fields filtered by
     * NodeTypeFieldVoter::VIEW) with its children.
     */
    public function testExportNestsNodeItems(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $homeId = $this->nodeId('Page level 1');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/export', ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $home = $response->toArray();
        self::assertSame('/api/admin/nodes/'.$homeId.'/export', $home['@id']);
        self::assertSame('AdminNodeExport', $home['@type']);
        $item = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId, ['auth_bearer' => $secret])->toArray();
        self::assertEqualsCanonicalizing([...array_keys($item), 'children'], array_keys($home));
        self::assertSame(self::content($item), self::content($home));

        // Default depth: the children, not their own children.
        self::assertSame($this->childIds($homeId), array_column($home['children'], 'id'));
        foreach ($home['children'] as $child) {
            self::assertSame('/api/admin/nodes/'.$child['id'].'/export', $child['@id']);
            self::assertNull($child['children']);
        }
        $fields = $this->member($home['children'], 'Fields test node');
        $item = self::createClient()->request('GET', '/api/admin/nodes/'.$fields['id'], ['auth_bearer' => $secret])->toArray();
        self::assertSame(self::content($item), self::content($fields));
        // Custom-form fields need ROLE_ACCESS_CUSTOMFORMS.
        self::assertArrayNotHasKey('custom_form', $fields['sources'][0]['fields']);
        self::assertSame(
            [['id' => $this->nodeId('Page level 2'), 'label' => 'Page level 2', 'labelLocale' => 'en', 'accessible' => true]],
            $fields['sources'][0]['fields']['node_references'],
        );
    }

    public function testDepth(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $pageLevel2 = $this->nodeId('Page level 2');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel2.'/export?depth=0', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        self::assertNull($response->toArray()['children']);

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$pageLevel2.'/export?depth=10', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        $node = $response->toArray();
        $names = [];
        while ([] !== $node['children']) {
            self::assertCount(1, $node['children']);
            $node = $node['children'][0];
            $names[] = $node['nodeName'];
            self::assertIsArray($node['sources'][0]['fields']);
        }
        // The leaf is loaded: no children, not "not loaded".
        self::assertSame(['page-level-3', 'page-level-4', 'page-level-5'], $names);
    }

    public function testInvalidDepthIs400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $uri = '/api/admin/nodes/'.$this->nodeId('Page level 1').'/export';
        foreach (['?depth=abc', '?depth=-1', '?depth=01', '?depth[]=1'] as $query) {
            self::createClient()->request('GET', $uri.$query, ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }
    }

    /**
     * Children hidden from the back-office tree (stacks) are exported.
     */
    public function testHiddenChildrenAreExported(): void
    {
        $articlesId = $this->nodeId('Articles container');

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$articlesId.'/export', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $articles = $response->toArray();
        self::assertTrue($articles['hideChildren']);
        self::assertGreaterThan(0, \count($this->childIds($articlesId)));
        self::assertSame($this->childIds($articlesId), array_column($articles['children'], 'id'));
    }

    public function testLocaleFilter(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $node = $em->find(Node::class, $this->nodeId('Page level 3'));
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $source = (new NSPage($node, $french))->setSubTitle('Sous-titre');
        $source->setTitle('Page niveau 3');
        $em->persist($source);
        $em->flush();

        try {
            $secret = self::personaApiToken(Persona::EDITOR)['secret'];
            $uri = '/api/admin/nodes/'.$this->nodeId('Page level 2').'/export';
            $locales = fn (array $node): array => array_column($node['sources'], 'locale');

            $all = self::createClient()->request('GET', $uri, ['auth_bearer' => $secret])->toArray();
            self::assertSame(['en'], $locales($all));
            self::assertSame(['en', 'fr'], $locales($all['children'][0]));

            $french = self::createClient()->request('GET', $uri.'?locale[]=fr', ['auth_bearer' => $secret])->toArray();
            self::assertSame([], $locales($french));
            self::assertSame(['fr'], $locales($french['children'][0]));
            self::assertSame('Sous-titre', $french['children'][0]['sources'][0]['fields']['sub_title']);

            $both = self::createClient()->request('GET', $uri.'?locale[]=fr&locale[]=en', ['auth_bearer' => $secret])->toArray();
            self::assertSame(['en', 'fr'], $locales($both['children'][0]));
            $english = self::createClient()->request('GET', $uri.'?locale=en', ['auth_bearer' => $secret])->toArray();
            self::assertSame(['en'], $locales($english['children'][0]));

            foreach (['?locale[]=xx', '?locale[]=en&locale[]=xx', '?locale[a]=en'] as $query) {
                self::createClient()->request('GET', $uri.$query, ['auth_bearer' => $secret]);
                self::assertProblemJson(400);
            }
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes_sources WHERE id = ?', [$source->getId()]);
        }
    }

    /**
     * A chrooted user exports its chroot subtree only; a reference to a node it cannot read is opaque.
     */
    public function testChrootedExport(): void
    {
        $chrooted = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];
        foreach ([(string) $this->nodeId('Page level 1'), (string) $this->nodeId('Articles container'), (string) \PHP_INT_MAX, 'abc'] as $id) {
            self::createClient()->request('GET', '/api/admin/nodes/'.$id.'/export', ['auth_bearer' => $chrooted]);
            self::assertProblemJson(404);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $insideId = $this->nodeId('Page level 3');
        $draftId = $this->nodeId('Draft article');
        $em->persist((new NodesToNodes($em->getReference(Node::class, $insideId), $em->getReference(Node::class, $draftId)))
            ->setFieldName('node_references')
            ->setPosition(1));
        $em->flush();

        try {
            $response = self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 2').'/export?depth=5', ['auth_bearer' => $chrooted]);

            self::assertResponseIsSuccessful();
            $export = $response->toArray();
            // The parent is outside the chroot.
            self::assertNull($export['parent']);
            self::assertSame(
                [['id' => $draftId, 'label' => null, 'labelLocale' => null, 'accessible' => false]],
                $export['children'][0]['sources'][0]['fields']['node_references'],
            );
            $content = (string) self::getClient()->getResponse()->getContent();
            self::assertStringNotContainsString('Draft article', $content);
            self::assertStringNotContainsString('Page level 1', $content);
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes_to_nodes WHERE node_a_id = ?', [$insideId]);
        }
    }

    public function testDeletedChildrenAreExcluded(): void
    {
        $heroId = $this->nodeId('Hero block');
        $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [NodeStatus::DELETED->value, $heroId]);

        try {
            $homeId = $this->nodeId('Page level 1');
            $response = self::createClient()->request('GET', '/api/admin/nodes/'.$homeId.'/export', [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            ]);

            self::assertResponseIsSuccessful();
            $childIds = array_column($response->toArray()['children'], 'id');
            self::assertNotContains($heroId, $childIds);
            self::assertSame($this->childIds($homeId), $childIds);
        } finally {
            $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [NodeStatus::PUBLISHED->value, $heroId]);
        }
    }

    /**
     * A subtree larger than `roadiz_api.admin.tree_max_nodes` (lowered in the test environment)
     * is refused before its nodes are loaded.
     */
    public function testTooLargeSubtreeIs422(): void
    {
        $max = self::getContainer()->getParameter('roadiz_api.admin.tree_max_nodes');
        self::assertIsInt($max);
        $articlesId = $this->nodeId('Articles container');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $articles = $em->find(Node::class, $articlesId);
        self::assertInstanceOf(Node::class, $articles);
        $extra = [];
        for ($i = \count($this->childIds($articlesId)); $i < $max; ++$i) {
            $node = (new Node())->setNodeName('export-bound-'.$i)->setNodeTypeName('Article')->setParent($articles);
            $em->persist($node);
            $extra[] = $node;
        }
        $em->flush();

        try {
            self::createClient()->request('GET', '/api/admin/nodes/'.$articlesId.'/export', [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            ]);

            $problem = self::assertProblemJson(422);
            self::assertStringContainsString((string) $max, (string) ($problem['detail'] ?? ''));
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes WHERE node_name LIKE ?', ['export-bound-%']);
        }
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed> the node content, without its JSON-LD keys and children
     */
    private static function content(array $node): array
    {
        // Ancestors, tags, attribute values, realms, stack types, website, addresses and translation state are only read on the item.
        return array_diff_key($node, array_flip(['@context', '@id', '@type', 'children', 'ancestors', 'tags', 'attributeValues', 'realms', 'stackTypes', 'website', 'addresses', 'translationState']));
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
     * Ids of the children that are not deleted, in tree order.
     *
     * @return list<int>
     */
    private function childIds(int $parentId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn(
            'SELECT id FROM nodes WHERE status <= 40 AND parent_node_id = ? ORDER BY position, id',
            [$parentId],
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
}
