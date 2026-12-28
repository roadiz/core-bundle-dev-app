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
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes[/{id}]` and `GET /api/admin/capabilities?node=`: every node is filtered by
 * NodeVoter::READ (chroot included) in the query, all statuses but deleted are listed, realms do
 * not restrict back-office users (as in the back-office), and node-source fields are serialized
 * according to their node-type field, filtered by NodeTypeFieldVoter::VIEW.
 */
final class NodesTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testAuthenticationIsRequired(): void
    {
        foreach (['/api/admin/nodes', '/api/admin/nodes/'.$this->nodeId('Page level 1')] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testNodeAccessIsRequired(): void
    {
        $secret = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];

        self::createClient()->request('GET', '/api/admin/nodes', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
        // READ refused: the node is not revealed.
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1'), ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/capabilities?node='.$this->nodeId('Page level 1'), ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenReads(): void
    {
        $secret = self::credential(CredentialPersona::TOKEN_READONLY);

        self::createClient()->request('GET', '/api/admin/nodes', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1'), ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
    }

    public function testCollectionIsSortedAndPaginated(): void
    {
        $ids = array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE status <= 40 ORDER BY id'));

        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=5&page=2', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $collection = $response->toArray();
        self::assertSame(\count($ids), $collection['hydra:totalItems']);
        self::assertSame(\array_slice($ids, 5, 5), array_column($collection['hydra:member'], 'id'));
        self::assertSame('/api/admin/nodes?itemsPerPage=5&page=3', $collection['hydra:view']['hydra:next']);

        $member = $collection['hydra:member'][0];
        self::assertSame('/api/admin/nodes/'.$member['id'], $member['@id']);
        self::assertSame([
            '@id', '@type', 'id', 'nodeName', 'dynamicNodeName', 'nodeType', 'status', 'visible', 'locked', 'shadow', 'home',
            'hideChildren', 'childrenOrder', 'childrenOrderDirection', 'ttl', 'position', 'parent',
            'createdAt', 'updatedAt', 'sources', 'ancestors', 'tags', 'attributeValues', 'realms', 'stackTypes', 'website',
            'addresses', 'translationState', 'addressEffects',
        ], array_keys($member));
        // Fields are only read on the item.
        self::assertNull($member['sources'][0]['fields']);
    }

    public function testCollectionCanBeOrdered(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?search=page-level&order[nodeName]=desc', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['page-level-5', 'page-level-4', 'page-level-3', 'page-level-2', 'page-level-1'],
            array_column($response->toArray()['hydra:member'], 'nodeName'),
        );
    }

    /**
     * A chrooted user lists its chroot and its descendants only, totals included.
     */
    public function testChrootedCollectionStaysInsideChroot(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame(['page-level-2', 'page-level-3', 'page-level-4', 'page-level-5'], array_column($collection['hydra:member'], 'nodeName'));
        self::assertSame(4, $collection['hydra:totalItems']);
        // The parent of the chroot is not readable.
        self::assertNull($collection['hydra:member'][0]['parent']);
        self::assertSame($this->nodeId('Page level 2'), $collection['hydra:member'][1]['parent']);
    }

    public function testScopeOutsideChrootIs404(): void
    {
        $homeId = $this->nodeId('Page level 1');
        $chrooted = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];

        self::createClient()->request('GET', '/api/admin/nodes/'.$homeId, ['auth_bearer' => $chrooted]);
        self::assertProblemJson(404);
        foreach (['parent', 'under'] as $filter) {
            $details = [];
            foreach ([$homeId, \PHP_INT_MAX] as $id) {
                self::createClient()->request('GET', '/api/admin/nodes?'.$filter.'='.$id, ['auth_bearer' => $chrooted]);
                $details[] = self::assertProblemJson(404)['detail'] ?? null;
            }
            self::assertSame($details[0], $details[1]);
            self::createClient()->request('GET', '/api/admin/nodes?'.$filter.'='.\PHP_INT_MAX, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
            self::assertProblemJson(404);
        }

        $response = self::createClient()->request('GET', '/api/admin/nodes?parent='.$this->nodeId('Page level 3'), ['auth_bearer' => $chrooted]);
        self::assertResponseIsSuccessful();
        self::assertSame(['page-level-4'], array_column($response->toArray()['hydra:member'], 'nodeName'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filterProvider(): iterable
    {
        yield 'node-type and status' => ['nodeType=Article&status=draft', ['Draft article']];
        yield 'several node-types' => ['nodeType[]=ArticleContainer&nodeType[]=AliasBlock', ['Articles container', 'Hero alias block']];
        yield 'node name' => ['nodeName=page-level-3', ['Page level 3']];
        yield 'search in titles' => ['search=Feature child', ['Feature child block']];
        yield 'search in node names' => ['search=page-level-4', ['Page level 4']];
        yield 'shadow' => ['shadow=true', ['Articles container']];
        yield 'not visible' => ['visible=false&nodeType=Page', []];
        yield 'path of a page' => ['path=/page-level-3', ['Page level 3']];
        yield 'path of the home' => ['path=/', ['Page level 1']];
        yield 'unknown path' => ['path=/does-not-exist', []];
        yield 'updated after' => ['updatedAt[after]=2000-01-01&nodeName=page-level-1', ['Page level 1']];
        yield 'updated before' => ['updatedAt[before]=2000-01-01', []];
    }

    /**
     * @dataProvider filterProvider
     *
     * @param list<string> $titles
     */
    public function testFilters(string $query, array $titles): void
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=50&'.$query, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing($titles, $this->titles($response->toArray()['hydra:member']));
    }

    public function testTagFilter(): void
    {
        $tagId = (int) $this->connection()->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'");
        $articleId = $this->nodeId('Article 1');

        $response = self::createClient()->request('GET', '/api/admin/nodes?tags[]='.$tagId, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([$articleId], array_column($response->toArray()['hydra:member'], 'id'));
    }

    /**
     * The admin path resolution also finds unpublished nodes, inside the user's scope only.
     */
    public function testPathFindsDrafts(): void
    {
        $draftId = $this->nodeId('Draft article');
        $path = '/'.$this->connection()->fetchOne('SELECT node_name FROM nodes WHERE id = ?', [$draftId]);

        $response = self::createClient()->request('GET', '/api/admin/nodes?path='.$path, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([$draftId], array_column($response->toArray()['hydra:member'], 'id'));

        $response = self::createClient()->request('GET', '/api/admin/nodes?path='.$path, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $response->toArray()['hydra:totalItems']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'unknown status' => ['status=unknown'];
        yield 'non-numeric parent' => ['parent=abc'];
        yield 'bad under' => ['under=abc'];
        yield 'list of under' => ['under[]=1'];
        yield 'unknown missing locale' => ['missingLocale=xx'];
        yield 'bad title order' => ['order[title]=up'];
        yield 'unknown order' => ['order[password]=asc'];
        yield 'bad order direction' => ['order[nodeName]=sideways'];
        yield 'bad date' => ['updatedAt[after]=not-a-date'];
        yield 'bad boolean' => ['visible=maybe'];
        yield 'non-numeric tag' => ['tags[]=abc'];
        yield 'array search' => ['search[]=a'];
    }

    /**
     * @dataProvider invalidFilterProvider
     */
    public function testInvalidFilterIs400(string $query): void
    {
        self::createClient()->request('GET', '/api/admin/nodes?'.$query, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertProblemJson(400);
    }

    public function testItemIsNormalizedByNodeType(): void
    {
        $node = $this->getNode($this->nodeId('Fields test node'), Persona::ADMIN);

        self::assertSame('Fields', $node['nodeType']);
        self::assertSame('published', $node['status']);
        self::assertSame($this->nodeId('Page level 1'), $node['parent']);
        self::assertCount(1, $node['sources']);
        $source = $node['sources'][0];
        self::assertSame(['@id', '@type', 'id', 'node', 'locale', 'title', 'publishedAt', 'unpublishedAt', 'metaTitle', 'metaDescription', 'noIndex', 'fields', 'urlAliases', 'addressEffects'], array_keys($source));
        self::assertSame('Fields test node', $source['title']);
        self::assertNull($source['unpublishedAt']);
        $fields = $source['fields'];

        self::assertSame('All field types coverage', $fields['sub_title']);
        self::assertSame('#00FF00', $fields['color']);
        self::assertTrue($fields['sticky']);
        self::assertFalse($fields['stickytest']);
        self::assertSame('dark', $fields['layout']);
        self::assertSame('FR', $fields['country']);
        self::assertIsInt($fields['price']);
        self::assertIsString($fields['amount']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $fields['datetime']);
        self::assertIsArray($fields['geolocation']);
        self::assertCount(2, $fields['multi_geolocation']);
        self::assertSame([['id' => $this->nodeId('Page level 2'), 'label' => 'Page level 2', 'labelLocale' => 'en', 'accessible' => true]], $fields['node_references']);
        self::assertSame([], $fields['custom_form']);
        self::assertNull($fields['main_user']);
        self::assertSame([], $fields['images']);
        // Children are listed with ?parent=.
        self::assertArrayNotHasKey('children', $fields);
    }

    /**
     * Every editable content of a node, in all its translations, in one call (`rz source view
     * 12 --all-locales`): default translation first.
     */
    public function testItemReadsEveryTranslation(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $nodeId = $this->nodeId('Page level 3');
        $node = $em->find(Node::class, $nodeId);
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $source = (new NSPage($node, $french))->setSubTitle('Sous-titre');
        $source->setTitle('Page niveau 3');
        $em->persist($source);
        $em->flush();

        try {
            $sources = $this->getNode($nodeId, Persona::EDITOR_CHROOTED)['sources'];
            self::assertSame(['en', 'fr'], array_column($sources, 'locale'));
            self::assertSame(['Page level 3', 'Page niveau 3'], array_column($sources, 'title'));
            self::assertSame('Sous-titre', $sources[1]['fields']['sub_title']);
            self::assertNotSame('Sous-titre', $sources[0]['fields']['sub_title']);
            self::assertSame(array_keys($sources[0]['fields']), array_keys($sources[1]['fields']));
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes_sources WHERE id = ?', [$source->getId()]);
        }
    }

    /**
     * NodeTypeFieldVoter::VIEW: custom-form fields need ROLE_ACCESS_CUSTOMFORMS.
     */
    public function testFieldsAreFilteredByViewVote(): void
    {
        $fields = $this->getNode($this->nodeId('Fields test node'), Persona::EDITOR)['sources'][0]['fields'];

        self::assertArrayNotHasKey('custom_form', $fields);
        self::assertArrayHasKey('node_references', $fields);
    }

    public function testRelationsAreIdsAndLabels(): void
    {
        $homeId = $this->nodeId('Page level 1');
        $user = self::persona(Persona::EDITOR);
        $this->setHomeMainUser($homeId, $user);

        try {
            $fields = $this->getNode($homeId, Persona::EDITOR)['sources'][0]['fields'];
            self::assertSame(['id' => $user->getId(), 'label' => Persona::EDITOR->username(), 'labelLocale' => null, 'accessible' => true], $fields['main_user']);
            self::assertStringNotContainsString('@example.test', (string) json_encode($fields));
        } finally {
            $this->setHomeMainUser($homeId, null);
        }
    }

    /**
     * A reference to a node the user cannot read is opaque (id only), unless it is published:
     * the back-office explorer lets a chrooted user pick published nodes anywhere.
     */
    public function testUnreadableReferenceIsOpaque(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $insideId = $this->nodeId('Page level 3');
        $draftId = $this->nodeId('Draft article');
        $homeId = $this->nodeId('Page level 1');
        foreach ([[$draftId, 1], [$homeId, 2]] as [$targetId, $position]) {
            $em->persist((new NodesToNodes($em->getReference(Node::class, $insideId), $em->getReference(Node::class, $targetId)))
                ->setFieldName('node_references')
                ->setPosition($position));
        }
        $em->flush();

        try {
            $chrooted = $this->getNode($insideId, Persona::EDITOR_CHROOTED)['sources'][0]['fields']['node_references'];
            self::assertSame([
                ['id' => $draftId, 'label' => null, 'labelLocale' => null, 'accessible' => false],
                ['id' => $homeId, 'label' => 'Page level 1', 'labelLocale' => 'en', 'accessible' => true],
            ], $chrooted);
            self::assertStringNotContainsString('Draft article', (string) self::getClient()->getResponse()->getContent());

            $editor = $this->getNode($insideId, Persona::EDITOR)['sources'][0]['fields']['node_references'];
            self::assertSame(['id' => $draftId, 'label' => 'Draft article', 'labelLocale' => 'en', 'accessible' => true], $editor[0]);
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes_to_nodes WHERE node_a_id = ?', [$insideId]);
        }
    }

    /**
     * Realms protect the public website: back-office users read realm nodes and their blocks as
     * in the back-office, with chroot and roles only.
     */
    public function testRealmsDoNotRestrictBackOfficeUsers(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $homeId = $this->nodeId('Page level 1');
        $insideId = $this->nodeId('Page level 3');
        $realms = [];
        foreach ([[RealmInterface::BEHAVIOUR_DENY, $insideId], [RealmInterface::BEHAVIOUR_HIDE_BLOCKS, $homeId]] as [$behaviour, $nodeId]) {
            $realm = (new Realm())
                ->setName('API admin test '.$behaviour)
                ->setType(RealmInterface::TYPE_ROLE)
                ->setRole('ROLE_SUPERADMIN')
                ->setBehaviour($behaviour);
            $em->persist($realm);
            $em->persist((new RealmNode())
                ->setRealm($realm)
                ->setNode($em->getReference(Node::class, $nodeId))
                ->setInheritanceType(RealmInterface::INHERITANCE_ROOT));
            $realms[] = $realm;
        }
        $em->flush();

        try {
            self::assertSame('page-level-3', $this->getNode($insideId, Persona::EDITOR_CHROOTED)['nodeName']);

            $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=50&parent='.$homeId, [
                'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            ]);
            self::assertResponseIsSuccessful();
            self::assertContains('Hero block', $this->titles($response->toArray()['hydra:member']));
        } finally {
            foreach ($realms as $realm) {
                $this->connection()->executeStatement('DELETE FROM realms WHERE id = ?', [$realm->getId()]);
            }
        }
    }

    public function testPropertySelection(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$this->nodeId('Page level 1').'?properties[]=nodeName&properties[sources][]=title', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $node = $response->toArray();
        self::assertSame(['@context', '@id', '@type', 'nodeName', 'sources'], array_keys($node));
        self::assertSame(['@id', '@type', 'title'], array_keys($node['sources'][0]));
    }

    public function testUnknownNodeIs404(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
            self::createClient()->request('GET', '/api/admin/nodes/'.$id, ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
    }

    /**
     * @return iterable<string, array{Persona, bool, string, array<string, bool>}>
     */
    public static function nodeCapabilitiesProvider(): iterable
    {
        $none = array_fill_keys([
            'CREATE', 'DUPLICATE', 'EDIT_CONTENT', 'EDIT_BASE_CONTENT', 'EDIT_SETTING', 'EDIT_STATUS', 'EDIT_TAGS', 'EDIT_REALMS', 'EDIT_ATTRIBUTE', 'DELETE',
            'PUBLISH', 'UNPUBLISH', 'ARCHIVE', 'UNDELETE', 'MOVE', 'EDIT_HOME', 'TRANSTYPE', 'TRANSLATE',
        ], false);
        $editorWrites = [...$none, 'CREATE' => true, 'DUPLICATE' => true, 'EDIT_CONTENT' => true, 'EDIT_BASE_CONTENT' => true, 'EDIT_TAGS' => true, 'TRANSLATE' => true];

        // READ_LOGS needs ROLE_ACCESS_NODES or ROLE_ACCESS_LOGS, outside the chroot node itself.
        yield 'editor on a page' => [Persona::EDITOR, false, 'Page level 2', ['READ' => true, 'READ_LOGS' => true, ...$editorWrites]];
        yield 'editor read-only token' => [Persona::EDITOR, true, 'Page level 2', ['READ' => true, 'READ_LOGS' => true, ...$none]];
        // The chroot itself is readable, accepts children and its content is editable by its chrooted user:
        // its base content, translations and composite workflow attributes stay denied.
        yield 'chrooted on its chroot' => [Persona::EDITOR_CHROOTED, false, 'Page level 2', ['READ' => true, 'READ_LOGS' => false, ...$none, 'CREATE' => true, 'EDIT_CONTENT' => true]];
        yield 'chrooted inside its chroot' => [Persona::EDITOR_CHROOTED, false, 'Page level 3', ['READ' => true, 'READ_LOGS' => true, ...$editorWrites]];
        yield 'publisher on a page' => [Persona::PUBLISHER, false, 'Page level 2', ['READ' => true, 'READ_LOGS' => true, ...$editorWrites, 'EDIT_STATUS' => true, 'PUBLISH' => true, 'UNPUBLISH' => true, 'ARCHIVE' => true]];
        yield 'deleter on a page' => [Persona::DELETER, false, 'Page level 2', ['READ' => true, 'READ_LOGS' => true, ...$editorWrites, 'DELETE' => true, 'UNDELETE' => true]];
        // Every node role (status, deletion, settings, realms, attributes): every attribute.
        $all = array_fill_keys(array_keys(['READ' => true, 'READ_LOGS' => true, ...$none]), true);
        yield 'admin on a page' => [Persona::ADMIN, false, 'Page level 2', $all];
        yield 'superadmin on a page' => [Persona::SUPERADMIN, false, 'Page level 2', $all];
        yield 'superadmin read-only token' => [Persona::SUPERADMIN, true, 'Page level 2', ['READ' => true, 'READ_LOGS' => true, ...$none]];
    }

    /**
     * @dataProvider nodeCapabilitiesProvider
     *
     * @param array<string, bool> $attributes
     */
    public function testNodeCapabilities(Persona $persona, bool $readOnly, string $title, array $attributes): void
    {
        $nodeId = $this->nodeId($title);
        $response = self::createClient()->request('GET', '/api/admin/capabilities?node='.$nodeId, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $capabilities = $response->toArray();
        self::assertSame($nodeId, $capabilities['node']);
        ksort($attributes);
        ksort($capabilities['attributes']);
        self::assertSame($attributes, $capabilities['attributes']);
    }

    public function testNodeCapabilitiesOutsideScope(): void
    {
        $chrooted = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];

        foreach ([$this->nodeId('Page level 1'), \PHP_INT_MAX] as $nodeId) {
            self::createClient()->request('GET', '/api/admin/capabilities?node='.$nodeId, ['auth_bearer' => $chrooted]);
            self::assertProblemJson(404);
        }
        foreach (['abc', '-1', '1.5'] as $nodeId) {
            self::createClient()->request('GET', '/api/admin/capabilities?node='.$nodeId, ['auth_bearer' => $chrooted]);
            self::assertProblemJson(400);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getNode(int $id, Persona $persona): array
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$id, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @param list<array<string, mixed>> $members
     *
     * @return list<string>
     */
    private function titles(array $members): array
    {
        return array_map(fn (array $member) => $member['sources'][0]['title'], $members);
    }

    private function setHomeMainUser(int $homeId, ?User $user): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $home = $em->find(NSPage::class, (int) $this->connection()->fetchOne('SELECT id FROM nodes_sources WHERE node_id = ?', [$homeId]));
        self::assertInstanceOf(NSPage::class, $home);
        $home->setMainUser(null === $user ? null : $em->find(User::class, $user->getId()));
        $em->flush();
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
