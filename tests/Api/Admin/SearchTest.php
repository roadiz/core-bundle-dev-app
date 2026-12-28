<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/search?search=`: groups `nodes_sources`, `documents`, `tags`, `folders`,
 * `custom_forms`, `node_types`, `settings`, `setting_groups`, `translations`, `groups` and `users`, each limited to
 * the items the actor may read (totals included) with the same SQL filtering as the collections,
 * at most `itemsPerPage` items per group; `?group=&page=` pages one group.
 */
final class SearchTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'tags' => [], 'folders' => [], 'custom_forms' => [], 'settings' => [], 'settings_groups' => [], 'usergroups' => []];
    /** @var list<array{string, mixed, int}> original values to restore: SQL, value, id */
    private array $restore = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apisearch'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        foreach (array_reverse($this->restore) as [$sql, $value, $id]) {
            $connection->executeStatement($sql, [$value, $id]);
        }
        foreach ($this->created as $table => $ids) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$ids]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        self::createClient()->request('GET', '/api/admin/search?search=page');
        self::assertProblemJson(401);
        self::createClient()->request('GET', '/api/admin/search?search=page', ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
        self::assertProblemJson(401);
    }

    public function testReadOnlyTokenSearches(): void
    {
        self::createClient()->request('GET', '/api/admin/search?search=page', ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueryProvider(): iterable
    {
        yield 'missing search' => [''];
        yield 'blank search' => ['search=%20%20'];
        yield 'one character' => ['search=a'];
        yield 'array search' => ['search[]=page'];
        yield 'unknown group' => ['search=page&group=unknown'];
        yield 'page without group' => ['search=page&page=2'];
        yield 'too many items per page' => ['search=page&itemsPerPage=101'];
        yield 'unknown status' => ['search=page&status[]=unknown'];
        yield 'invalid under' => ['search=page&under=abc'];
        yield 'map node type' => ['search=page&nodeType[a]=Page'];
    }

    /**
     * @dataProvider invalidQueryProvider
     */
    public function testInvalidQueryIs400(string $query): void
    {
        self::createClient()->request('GET', '/api/admin/search?'.$query, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);

        self::assertProblemJson(400);
    }

    /**
     * The text of any text field is searched, not only titles; `matches` names the matching fields.
     */
    public function testMatchesTextFields(): void
    {
        $this->setPageField('Page level 3', 'content', 'Lorem '.strtoupper($this->token).' ipsum');
        $this->setPageField('Page level 4', 'subTitle', $this->token);

        $search = $this->get('/api/admin/search?search='.$this->token, Persona::EDITOR);

        self::assertSame('/api/admin/search', $search['@id']);
        self::assertSame('AdminSearch', $search['@type']);
        self::assertSame($this->token, $search['search']);
        self::assertEqualsCanonicalizing(['nodes_sources', 'documents', 'tags', 'folders', 'custom_forms', 'node_types', 'settings', 'setting_groups', 'translations', 'groups', 'users'], array_column($search['groups'], 'key'));
        $group = self::group($search, 'nodes_sources');
        self::assertSame(['key', 'label', 'total', 'items', 'next'], array_keys($group));
        self::assertSame('Node-sources', $group['label']);
        self::assertSame(2, $group['total']);
        self::assertEqualsCanonicalizing([
            [
                'node' => $this->nodeId('Page level 3'),
                'nodeSource' => $this->sourceId('Page level 3'),
                'locale' => 'en',
                'title' => 'Page level 3',
                'nodeType' => 'Page',
                'status' => 'published',
                'matches' => ['content'],
            ],
            [
                'node' => $this->nodeId('Page level 4'),
                'nodeSource' => $this->sourceId('Page level 4'),
                'locale' => 'en',
                'title' => 'Page level 4',
                'nodeType' => 'Page',
                'status' => 'published',
                'matches' => ['sub_title'],
            ],
        ], $group['items']);
        self::assertSame(['key' => 'tags', 'label' => 'Tags', 'total' => 0, 'items' => [], 'next' => null], self::group($search, 'tags'));

        // Titles too, case insensitive; LIKE wildcards are literal.
        $titles = self::group($this->get('/api/admin/search?search=PAGE%20LEVEL%203', Persona::EDITOR), 'nodes_sources');
        self::assertSame(['Page level 3'], array_column($titles['items'], 'title'));
        self::assertSame(['title'], $titles['items'][0]['matches']);
        self::assertSame(0, self::group($this->get('/api/admin/search?search=page%25level', Persona::EDITOR), 'nodes_sources')['total']);
    }

    /**
     * Nodes outside the chroot are neither listed nor counted; `under` restricts to a subtree and
     * answers 404 outside the chroot.
     */
    public function testChrootAndUnderScopeTheNodes(): void
    {
        $this->setPageField('Page level 1', 'content', $this->token);
        $this->setPageField('Page level 3', 'content', $this->token);

        self::assertSame(2, self::group($this->get('/api/admin/search?search='.$this->token, Persona::EDITOR), 'nodes_sources')['total']);
        $chrooted = self::group($this->get('/api/admin/search?search='.$this->token, Persona::EDITOR_CHROOTED), 'nodes_sources');
        self::assertSame(1, $chrooted['total']);
        self::assertSame(['Page level 3'], array_column($chrooted['items'], 'title'));

        $under = self::group($this->get('/api/admin/search?search='.$this->token.'&under='.$this->chrootId(), Persona::EDITOR), 'nodes_sources');
        self::assertSame(['Page level 3'], array_column($under['items'], 'title'));

        $secret = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];
        foreach ([(string) $this->nodeId('Page level 1'), (string) \PHP_INT_MAX] as $id) {
            self::createClient()->request('GET', '/api/admin/search?search='.$this->token.'&under='.$id, ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
        // `under` needs NodeVoter::READ: not revealed.
        self::createClient()->request('GET', '/api/admin/search?search='.$this->token.'&under='.$this->chrootId(), ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertProblemJson(404);
    }

    /**
     * Statuses as `/api/admin/nodes`: every status but deleted, unless `status[]` asks for them.
     */
    public function testStatusesAreFilteredAsTheNodesCollection(): void
    {
        $this->setPageField('Page level 3', 'content', $this->token);
        $this->setPageField('Page level 4', 'content', $this->token);
        $this->setNodeStatus('Page level 3', NodeStatus::DRAFT);
        $this->setNodeStatus('Page level 4', NodeStatus::DELETED);

        $all = self::group($this->get('/api/admin/search?search='.$this->token, Persona::EDITOR), 'nodes_sources');
        self::assertSame(['Page level 3'], array_column($all['items'], 'title'));
        self::assertSame('draft', $all['items'][0]['status']);
        $deleted = self::group($this->get('/api/admin/search?search='.$this->token.'&status[]=deleted', Persona::EDITOR), 'nodes_sources');
        self::assertSame(['Page level 4'], array_column($deleted['items'], 'title'));
        self::assertSame(0, self::group($this->get('/api/admin/search?search='.$this->token.'&status=published', Persona::EDITOR), 'nodes_sources')['total']);
    }

    public function testNodeTypeAndLocaleFilters(): void
    {
        $this->setPageField('Page level 3', 'content', $this->token);

        foreach ([
            'nodeType[]=Page' => 1,
            'nodeType[]=BasicBlock&nodeType[]=Page' => 1,
            'nodeType[]=BasicBlock' => 0,
            'locale=en' => 1,
            'locale=fr' => 0,
        ] as $query => $total) {
            self::assertSame($total, self::group($this->get('/api/admin/search?search='.$this->token.'&'.$query, Persona::EDITOR), 'nodes_sources')['total'], $query);
        }
    }

    /**
     * Each group is capped to `itemsPerPage`; `next` pages the group alone, filters kept.
     */
    public function testGroupsArePaginated(): void
    {
        foreach (['Page level 3', 'Page level 4', 'Page level 5'] as $title) {
            $this->setPageField($title, 'content', $this->token);
        }

        $group = self::group($this->get('/api/admin/search?search='.$this->token.'&nodeType=Page&itemsPerPage=2', Persona::EDITOR), 'nodes_sources');
        self::assertSame(3, $group['total']);
        self::assertCount(2, $group['items']);
        self::assertSame('/api/admin/search?search='.$this->token.'&nodeType%5B0%5D=Page&group=nodes_sources&page=2&itemsPerPage=2', $group['next']);

        $page = $this->get($group['next'], Persona::EDITOR);
        self::assertSame(['nodes_sources'], array_column($page['groups'], 'key'));
        self::assertSame(3, $page['groups'][0]['total']);
        self::assertCount(1, $page['groups'][0]['items']);
        self::assertNull($page['groups'][0]['next']);
        self::assertNotContains($page['groups'][0]['items'][0], $group['items']);
    }

    /**
     * Same filtering as `/api/admin/documents?search=`: private documents included, raw copies
     * excluded.
     */
    public function testDocumentsAreFilteredAsTheDocumentsCollection(): void
    {
        $public = $this->createDocument('public');
        $private = $this->createDocument('private', private: true);
        $this->createDocument('raw', raw: true);

        $group = self::group($this->get('/api/admin/search?search='.$this->token, Persona::EDITOR), 'documents');

        self::assertSame(2, $group['total']);
        self::assertEqualsCanonicalizing([
            ['id' => $public->getId(), 'label' => $public->getFilename(), 'labelLocale' => null, 'matchLocale' => null, 'filename' => $public->getFilename(), 'mimeType' => 'application/pdf', 'private' => false],
            ['id' => $private->getId(), 'label' => $private->getFilename(), 'labelLocale' => null, 'matchLocale' => null, 'filename' => $private->getFilename(), 'mimeType' => 'application/pdf', 'private' => true],
        ], $group['items']);
        self::assertSame($group['total'], $this->get('/api/admin/documents?search='.$this->token, Persona::EDITOR)['hydra:totalItems']);
    }

    public function testTagsAreSearched(): void
    {
        $em = $this->em();
        $tag = (new Tag())->setTagName($this->token.'-tag');
        $em->persist($tag);
        $em->flush();
        $this->created['tags'][] = (int) $tag->getId();

        self::assertSame(
            ['key' => 'tags', 'label' => 'Tags', 'total' => 1, 'items' => [['id' => $tag->getId(), 'tagName' => $tag->getTagName(), 'name' => $tag->getTagName(), 'nameLocale' => null, 'matchLocale' => null]], 'next' => null],
            self::group($this->get('/api/admin/search?search='.$this->token, Persona::EDITOR), 'tags'),
        );
    }

    /**
     * The label is in the default language, `matchLocale` tells where the text was found.
     */
    public function testLanguageOfTheMatchIsGiven(): void
    {
        $em = $this->em();
        $tag = (new Tag())->setTagName('tag-'.uniqid());
        $em->persist($tag);
        foreach (['en' => 'English name', 'fr' => 'Nom '.$this->token] as $locale => $name) {
            $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
            self::assertNotNull($translation);
            $em->persist((new TagTranslation($tag, $translation))->setName($name));
        }
        $em->flush();
        $this->created['tags'][] = (int) $tag->getId();

        self::assertSame(
            [['id' => $tag->getId(), 'tagName' => $tag->getTagName(), 'name' => 'English name', 'nameLocale' => 'en', 'matchLocale' => 'fr']],
            self::group($this->get('/api/admin/search?search='.strtoupper($this->token), Persona::EDITOR), 'tags')['items'],
        );
    }

    /**
     * Folders, custom forms and settings need their roles (ROLE_ACCESS_DOCUMENTS,
     * _CUSTOMFORMS, _SETTINGS); setting values are never searched.
     */
    public function testFoldersCustomFormsAndSettingsAreSearched(): void
    {
        [$folder, $customForm, $setting] = $this->createFolderCustomFormAndSetting();
        $hidden = (new Setting())->setName('apisearch_hidden_'.uniqid())->setValue($this->token);
        $this->em()->persist($hidden);
        $this->em()->flush();
        $this->created['settings'][] = (int) $hidden->getId();

        $admin = $this->get('/api/admin/search?search='.$this->token, Persona::ADMIN);
        self::assertSame(
            ['key' => 'folders', 'label' => 'Folders', 'total' => 1, 'items' => [['id' => $folder->getId(), 'folderName' => $folder->getFolderName(), 'name' => $folder->getFolderName(), 'nameLocale' => null, 'matchLocale' => null]], 'next' => null],
            self::group($admin, 'folders'),
        );
        self::assertSame([['id' => $customForm->getId(), 'name' => $customForm->getName(), 'displayName' => 'Form '.$this->token]], self::group($admin, 'custom_forms')['items']);
        self::assertSame([['id' => $setting->getId(), 'name' => $setting->getName(), 'settingGroup' => null]], self::group($admin, 'settings')['items']);

        $editor = $this->get('/api/admin/search?search='.$this->token, Persona::EDITOR);
        self::assertSame(1, self::group($editor, 'folders')['total']);
        self::assertSame(0, self::group($editor, 'custom_forms')['total']);
        self::assertSame(0, self::group($editor, 'settings')['total']);
    }

    /**
     * Each group needs the role of its list: ROLE_ACCESS_SETTINGS, ROLE_ACCESS_GROUPS, ROLE_BACKEND_USER for
     * translations.
     */
    public function testSettingGroupsTranslationsAndUserGroupsAreSearched(): void
    {
        $em = $this->em();
        $settingGroup = (new SettingGroup())->setName('Settings '.$this->token);
        $group = (new Group())->setName('Users '.$this->token);
        $em->persist($settingGroup);
        $em->persist($group);
        $em->flush();
        $this->created['settings_groups'][] = (int) $settingGroup->getId();
        $this->created['usergroups'][] = (int) $group->getId();

        $uri = '/api/admin/search?search='.strtoupper($this->token);
        $admin = $this->get($uri, Persona::SUPERADMIN);
        self::assertSame([['id' => $settingGroup->getId(), 'name' => $settingGroup->getName()]], self::group($admin, 'setting_groups')['items']);
        self::assertSame([['id' => $group->getId(), 'name' => $group->getName()]], self::group($admin, 'groups')['items']);
        foreach (['setting_groups', 'groups'] as $key) {
            self::assertSame(1, self::group($admin, $key)['total']);
            self::assertSame(0, self::group($this->get($uri, Persona::EDITOR), $key)['total']);
        }

        // By name or locale, for every back-office user, as /api/admin/translations.
        $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertNotNull($translation);
        foreach ([$translation->getName(), 'FR'] as $text) {
            self::assertContains([
                'id' => $translation->getId(),
                'name' => $translation->getName(),
                'locale' => 'fr',
                'available' => $translation->isAvailable(),
                'defaultTranslation' => false,
            ], self::group($this->get('/api/admin/search?search='.rawurlencode($text), Persona::BACKEND_MINIMAL), 'translations')['items']);
        }
    }

    public function testNodeTypesAreSearched(): void
    {
        $group = self::group($this->get('/api/admin/search?search=articleCONT', Persona::EDITOR), 'node_types');

        self::assertSame(['ArticleContainer'], array_column($group['items'], 'name'));
        self::assertSame(['name', 'displayName', 'color'], array_keys($group['items'][0]));
        self::assertSame(0, self::group($this->get('/api/admin/search?search=articleCONT', Persona::USER_MANAGER), 'node_types')['total']);
    }

    /**
     * Users as UserVoter::VIEW: ROLE_ACCESS_USERS, super admins to super admins only, chroot scope.
     */
    public function testUsersAreFilteredAsUserVoterView(): void
    {
        $usernames = fn (Persona $persona) => array_column(self::group($this->get('/api/admin/search?search=persona_&group=users&itemsPerPage=100', $persona), 'users')['items'], 'username');

        $manager = $usernames(Persona::USER_MANAGER);
        self::assertContains(Persona::EDITOR->username(), $manager);
        self::assertContains(Persona::ADMIN->username(), $manager);
        self::assertNotContains(Persona::SUPERADMIN->username(), $manager);
        self::assertNotContains(Persona::SUPERADMIN->username(), $usernames(Persona::ADMIN));
        self::assertContains(Persona::SUPERADMIN->username(), $usernames(Persona::SUPERADMIN));

        // Chrooted: only users chrooted inside its own chroot (itself included).
        self::assertEqualsCanonicalizing(
            [Persona::EDITOR_CHROOTED->username(), Persona::USER_MANAGER_CHROOTED->username()],
            $usernames(Persona::USER_MANAGER_CHROOTED),
        );

        $user = self::group($this->get('/api/admin/search?search='.Persona::EDITOR->username().'&group=users', Persona::USER_MANAGER), 'users')['items'][0];
        self::assertSame(['id', 'username', 'publicName'], array_keys($user));
        self::assertSame(0, self::group($this->get('/api/admin/search?search=persona_', Persona::EDITOR), 'users')['total']);
    }

    /**
     * A group needing a role the user lacks is empty: nothing listed nor counted.
     */
    public function testGroupsNeedTheirRoles(): void
    {
        $this->setPageField('Page level 3', 'content', $this->token);
        $this->createDocument('public');
        $em = $this->em();
        $tag = (new Tag())->setTagName($this->token.'-tag');
        $em->persist($tag);
        $em->flush();
        $this->created['tags'][] = (int) $tag->getId();
        $this->createFolderCustomFormAndSetting();

        foreach ([$this->token, 'persona_', 'page'] as $text) {
            $search = $this->get('/api/admin/search?search='.$text, Persona::BACKEND_MINIMAL);

            self::assertCount(11, $search['groups']);
            self::assertSame(array_fill(0, 11, 0), array_column($search['groups'], 'total'), $text);
            self::assertSame(array_fill(0, 11, []), array_column($search['groups'], 'items'), $text);
        }
    }

    /**
     * @return array{Folder, CustomForm, Setting} named after the token
     */
    private function createFolderCustomFormAndSetting(): array
    {
        $em = $this->em();
        $folder = (new Folder())->setFolderName($this->token.'-folder');
        $customForm = (new CustomForm())->setDisplayName('Form '.$this->token);
        // Setting names keep letters only: found by their description.
        $setting = (new Setting())->setName($this->token.'_setting')->setDescription('About '.$this->token);
        $em->persist($folder);
        $em->persist($customForm);
        $em->persist($setting);
        $em->flush();
        $this->created['folders'][] = (int) $folder->getId();
        $this->created['custom_forms'][] = (int) $customForm->getId();
        $this->created['settings'][] = (int) $setting->getId();

        return [$folder, $customForm, $setting];
    }

    /**
     * @param array<string, mixed> $search
     *
     * @return array<string, mixed>
     */
    private static function group(array $search, string $key): array
    {
        foreach ($search['groups'] as $group) {
            if ($key === $group['key']) {
                return $group;
            }
        }
        self::fail('No '.$key.' group.');
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        return $response->toArray();
    }

    /**
     * Sets a field of a fixture page (table and column from the mapping: node-sources inheritance
     * is configurable), restored after the test.
     */
    private function setPageField(string $title, string $property, string $value): void
    {
        $metadata = $this->em()->getClassMetadata(NSPage::class);
        $id = $this->sourceId($title);
        $table = $metadata->getTableName();
        $column = $metadata->getColumnName($property);
        $sql = \sprintf('UPDATE %s SET %s = ? WHERE id = ?', $table, $column);
        $this->restore[] = [$sql, $this->connection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$id]), $id];
        $this->connection()->executeStatement($sql, [$value, $id]);
    }

    private function setNodeStatus(string $title, NodeStatus $status): void
    {
        $id = $this->nodeId($title);
        $sql = 'UPDATE nodes SET status = ? WHERE id = ?';
        $this->restore[] = [$sql, $this->connection()->fetchOne('SELECT status FROM nodes WHERE id = ?', [$id]), $id];
        $this->connection()->executeStatement($sql, [$status->value, $id]);
    }

    private function createDocument(string $suffix, bool $private = false, bool $raw = false): Document
    {
        $document = (new Document())
            ->setFilename($this->token.'_'.$suffix.'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    private function sourceId(string $title): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes_sources WHERE title = ?', [$title]);
    }

    private function nodeId(string $title): int
    {
        return (int) $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', [$title]);
    }

    private function chrootId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
    }
}
