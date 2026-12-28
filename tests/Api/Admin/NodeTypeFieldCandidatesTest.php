<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Explorer\NodesExplorerProvider;
use App\Tests\Explorer\RoleExplorerProvider;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Security\Core\User\UserInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/node_types/{name}/fields/{field}/candidates`: values a relation field accepts,
 * as id and label, with the rules of the back-office explorers: node candidates are readable or
 * published nodes of the allowed types, providers require their own role, and fields the user
 * may not view (or documents fields) have no candidates.
 */
final class NodeTypeFieldCandidatesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected function tearDown(): void
    {
        NodesExplorerProvider::$nodes = [];
        parent::tearDown();
    }

    public function testAuthenticationAndRoleAreRequired(): void
    {
        $uri = '/api/admin/node_types/Page/fields/node_references/candidates';

        self::createClient()->request('GET', $uri);
        self::assertProblemJson(401);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertProblemJson(403);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
        self::assertResponseIsSuccessful();
    }

    public function testNodeCandidatesArePaginatedIdsAndLabels(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/Page/fields/node_references/candidates?search=Page level&itemsPerPage=2', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame(5, $collection['hydra:totalItems']);
        self::assertCount(2, $collection['hydra:member']);
        self::assertSame(['@id', '@type', 'id', 'label', 'labelLocale'], array_keys($collection['hydra:member'][0]));
        self::assertSame(['Page level 1', 'Page level 2'], array_column($collection['hydra:member'], 'label'));
        self::assertSame($this->nodeId('Page level 1'), $collection['hydra:member'][0]['id']);
    }

    /**
     * Same rule as the back-office node explorer: a chrooted user picks nodes inside its chroot,
     * and published nodes anywhere, never unpublished nodes outside its chroot.
     */
    public function testChrootedNodeCandidates(): void
    {
        $chrooted = $this->candidateIds('Page', 'node_references', Persona::EDITOR_CHROOTED, 'search=article&itemsPerPage=50');
        self::assertContains($this->nodeId('Article 1'), $chrooted);
        self::assertNotContains($this->nodeId('Draft article'), $chrooted);

        $editor = $this->candidateIds('Page', 'node_references', Persona::EDITOR, 'search=article&itemsPerPage=50');
        self::assertContains($this->nodeId('Draft article'), $editor);
    }

    public function testNodeCandidatesHaveAllowedTypes(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/AliasBlock/fields/block/candidates?itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $ids = array_column($response->toArray()['hydra:member'], 'id');
        self::assertNotSame([], $ids);
        $types = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT nodetype_name FROM nodes WHERE id IN ('.implode(',', array_map(intval(...), $ids)).')'
        );
        self::assertEqualsCanonicalizing(['BasicBlock', 'GroupBlock', 'ArticleFeedBlock'], $types);
    }

    /**
     * Entity joins: id and `displayable` label only, searched in the `searchable` fields.
     */
    public function testEntityJoinCandidates(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates?search=persona_editor&itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $labels = array_column($response->toArray()['hydra:member'], 'label');
        self::assertContains(Persona::EDITOR->username(), $labels);
        self::assertContains(Persona::EDITOR_CHROOTED->username(), $labels);
        self::assertNotContains(Persona::ADMIN->username(), $labels);
        self::assertStringNotContainsString('@example.test', (string) self::getClient()->getResponse()->getContent());
    }

    /**
     * A `classname` interface mapped by `resolve_target_entities` joins its entity.
     */
    public function testEntityJoinToResolvedInterface(): void
    {
        $client = $this->clientWithFieldConfiguration('main_user', "classname: '".UserInterface::class."'\ndisplayable: getUsername\nsearchable: [username]");
        $response = $client->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates?search=persona_editor&itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertContains(Persona::EDITOR->username(), array_column($response->toArray()['hydra:member'], 'label'));
    }

    /**
     * A `classname` that exists but is not mapped (NodeType is a plain class in an entity directory) has no candidates.
     */
    public function testEntityJoinToUnmappedClassHasNoCandidates(): void
    {
        $client = $this->clientWithFieldConfiguration('main_user', "classname: '".NodeType::class."'\ndisplayable: getName");
        $client->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testProviderCandidates(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/Page/fields/settings/candidates?itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        $names = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn('SELECT name FROM settings ORDER BY name');
        self::assertSame(\count($names), $collection['hydra:totalItems']);
        self::assertSame(\array_slice($names, 0, 50), array_column($collection['hydra:member'], 'label'));
    }

    /**
     * A provider declaring a role (RoleAwareExplorerProviderInterface) requires it, as in the
     * back-office explorer.
     */
    public function testProviderRoleIsRequired(): void
    {
        $client = $this->clientWithFieldConfiguration('folder', 'classname: '.RoleExplorerProvider::class);
        $client->request('GET', '/api/admin/node_types/Page/fields/folder/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertProblemJson(403);

        $client = $this->clientWithFieldConfiguration('folder', 'classname: '.RoleExplorerProvider::class);
        $client->request('GET', '/api/admin/node_types/Page/fields/folder/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
        ]);
        self::assertResponseIsSuccessful();
    }

    /**
     * Nodes listed by a provider are filtered as node candidates.
     */
    public function testProviderNodesAreFilteredByReadAccess(): void
    {
        $client = $this->clientWithFieldConfiguration('folder', 'classname: '.NodesExplorerProvider::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        NodesExplorerProvider::$nodes = array_map(
            fn (string $title) => $em->find(Node::class, $this->nodeId($title)) ?? throw new \RuntimeException($title),
            ['Page level 3', 'Draft article', 'Page level 1'],
        );

        $response = $client->request('GET', '/api/admin/node_types/Page/fields/folder/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([$this->nodeId('Page level 3'), $this->nodeId('Page level 1')], array_column($response->toArray()['hydra:member'], 'id'));
        $draftName = (string) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT node_name FROM nodes WHERE id = ?', [$this->nodeId('Draft article')]);
        self::assertStringNotContainsString($draftName, (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string, Persona}>
     */
    public static function noCandidatesProvider(): iterable
    {
        yield 'unknown node-type' => ['DoesNotExist', 'node_references', Persona::EDITOR];
        yield 'node-type class name' => [NSPage::class, 'node_references', Persona::EDITOR];
        yield 'unknown field' => ['Page', 'does_not_exist', Persona::EDITOR];
        yield 'text field' => ['Page', 'sub_title', Persona::EDITOR];
        yield 'children field' => ['Page', 'children', Persona::EDITOR];
        // Documents are not exposed yet.
        yield 'documents field' => ['Page', 'images', Persona::ADMIN];
        // NodeTypeFieldVoter::VIEW: custom-form fields need ROLE_ACCESS_CUSTOMFORMS.
        yield 'field not viewable' => ['Page', 'custom_form', Persona::EDITOR];
    }

    /**
     * @dataProvider noCandidatesProvider
     */
    public function testFieldWithoutCandidatesIs404(string $nodeType, string $field, Persona $persona): void
    {
        self::createClient()->request('GET', '/api/admin/node_types/'.rawurlencode($nodeType).'/fields/'.$field.'/candidates', [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);

        self::assertProblemJson(404);
    }

    public function testCustomFormCandidates(): void
    {
        self::createClient()->request('GET', '/api/admin/node_types/Page/fields/custom_form/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
        ]);

        self::assertResponseIsSuccessful();
    }

    /**
     * Entity joins to nodes would bypass the node rules: no candidates.
     */
    public function testEntityJoinToNodesHasNoCandidates(): void
    {
        $client = $this->clientWithFieldConfiguration('main_user', "classname: '".Node::class."'\ndisplayable: getNodeName");
        $client->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertProblemJson(404);
    }

    /**
     * `where` and `orderBy` criteria also apply to single-valued associations, as in the
     * back-office entity explorer.
     */
    public function testEntityJoinCriteriaOnAssociation(): void
    {
        $chrootId = $this->nodeId('Page level 2');
        $client = $this->clientWithFieldConfiguration('main_user', implode("\n", [
            "classname: '".User::class."'",
            'displayable: getUsername',
            'where:',
            '    - { field: chroot, value: '.$chrootId.' }',
            'orderBy:',
            '    - { field: chroot, direction: ASC }',
            '    - { field: username, direction: DESC }',
        ]));
        $response = $client->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates?itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [Persona::USER_MANAGER_CHROOTED->username(), Persona::EDITOR_CHROOTED->username()],
            array_column($response->toArray()['hydra:member'], 'label'),
        );
    }

    /**
     * A `where` criterion that cannot be applied is a misconfiguration: no candidates, rather
     * than every entity.
     */
    public function testUnknownEntityJoinCriterionHasNoCandidates(): void
    {
        $client = $this->clientWithFieldConfiguration('main_user', implode("\n", [
            "classname: '".User::class."'",
            'displayable: getUsername',
            'where:',
            '    - { field: does_not_exist, value: 1 }',
        ]));
        $client->request('GET', '/api/admin/node_types/Page/fields/main_user/candidates', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertProblemJson(404);
    }

    /**
     * `itemsPerPage=0` returns the total only, whatever the field type.
     *
     * @return iterable<string, array{string}>
     */
    public static function zeroItemsPerPageProvider(): iterable
    {
        yield 'nodes' => ['node_references'];
        yield 'entity join' => ['main_user'];
    }

    /**
     * @dataProvider zeroItemsPerPageProvider
     */
    public function testZeroItemsPerPage(string $field): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/Page/fields/'.$field.'/candidates?itemsPerPage=0', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame([], $collection['hydra:member']);
        self::assertGreaterThan(0, $collection['hydra:totalItems']);
    }

    public function testZeroItemsPerPageOfProvider(): void
    {
        $client = $this->clientWithFieldConfiguration('folder', 'classname: '.NodesExplorerProvider::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        NodesExplorerProvider::$nodes = array_map(
            fn (string $title) => $em->find(Node::class, $this->nodeId($title)) ?? throw new \RuntimeException($title),
            ['Page level 1', 'Page level 2'],
        );

        $response = $client->request('GET', '/api/admin/node_types/Page/fields/folder/candidates?itemsPerPage=0', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame([], $collection['hydra:member']);
        self::assertSame(2, $collection['hydra:totalItems']);
    }

    /**
     * Client whose next request reads a changed configuration (default values) of a Page field.
     */
    private function clientWithFieldConfiguration(string $fieldName, string $configuration): Client
    {
        $client = self::createClient();
        $client->disableReboot();
        $page = self::getContainer()->get(DecoratedNodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $page);
        $page->getFieldByName($fieldName)?->setDefaultValues($configuration);

        return $client;
    }

    /**
     * @return list<int>
     */
    private function candidateIds(string $nodeType, string $field, Persona $persona, string $query): array
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/'.$nodeType.'/fields/'.$field.'/candidates?'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();

        return array_column($response->toArray()['hydra:member'], 'id');
    }

    /**
     * Node id by its node-source title (fixture node names are generated, except pages').
     */
    private function nodeId(string $title): int
    {
        $id = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', [$title]);
        self::assertNotFalse($id, $title.' node is missing: load fixtures first.');

        return (int) $id;
    }
}
