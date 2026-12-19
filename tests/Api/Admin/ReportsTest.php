<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/reports` (reports the user may run) and `GET /api/admin/reports/{key}` (report
 * items, as far as readable, paginated).
 */
final class ReportsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const array REPORTS = ['broken_markdown_links', 'broken_references', 'documents_without_metadata', 'missing_required_content', 'missing_seo_metadata', 'missing_translations', 'unproposed_blocks', 'unpublished_parents'];

    private string $token;
    /** @var array<string, list<int>> ids to delete by table, in this order */
    private array $created = ['nodes_to_nodes' => [], 'url_aliases' => [], 'positioned_page_user' => [], 'nodes_sources' => [], 'custom_forms' => [], 'documents' => [], 'folders' => []];
    /** @var list<int> nodes whose stack types the test sets (none in the fixtures) */
    private array $stackTypeNodes = [];
    /** @var array<int, int> original statuses of the nodes changed by the test */
    private array $statuses = [];
    /** @var array<string, array<int, array<string, mixed>>> original column values by table and id */
    private array $originals = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apireport'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->statuses as $id => $status) {
            $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [$status, $id]);
        }
        foreach ($this->originals as $table => $rows) {
            foreach ($rows as $id => $values) {
                $this->connection()->update($table, $values, ['id' => $id]);
            }
        }
        $types = ['ids' => ArrayParameterType::INTEGER];
        $this->connection()->executeStatement('DELETE FROM stack_types WHERE node_id IN (:ids)', ['ids' => [0, ...$this->stackTypeNodes]], $types);
        foreach ($this->created as $table => $ids) {
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...array_reverse($ids)]], $types);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        foreach (['/api/admin/reports', '/api/admin/reports/unpublished_parents'] as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    public function testListIsFilteredByRoles(): void
    {
        self::assertSame([], $this->get('/api/admin/reports', Persona::BACKEND_MINIMAL)['hydra:member']);

        $list = $this->get('/api/admin/reports', Persona::EDITOR);
        self::assertSame(8, $list['hydra:totalItems']);
        self::assertSame(self::REPORTS, array_column($list['hydra:member'], 'key'));
        $report = $list['hydra:member'][5];
        self::assertSame(['@id', '@type', 'key', 'label', 'description', 'parameters', 'count', 'capped'], array_keys($report));
        self::assertNull($report['count']);
        self::assertNull($report['capped']);
        self::assertSame('AdminReport', $report['@type']);
        self::assertSame(['locale', 'compareFields', 'under', 'nodeType[]'], array_column($report['parameters'], 'name'));
        self::assertSame([true, false, false, false], array_column($report['parameters'], 'required'));
        foreach ([1, 6, 7] as $index) {
            self::assertSame(['under', 'nodeType[]'], array_column($list['hydra:member'][$index]['parameters'], 'name'));
        }
        foreach ([0, 3, 4] as $index) {
            self::assertSame(['locale', 'under', 'nodeType[]'], array_column($list['hydra:member'][$index]['parameters'], 'name'));
            self::assertSame([false, false, false], array_column($list['hydra:member'][$index]['parameters'], 'required'));
        }
    }

    /**
     * A report the user may not run is a 403 (whatever its parameters), an unknown report a 404.
     */
    public function testRunNeedsTheReportRoles(): void
    {
        $secret = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];
        foreach (self::REPORTS as $key) {
            self::createClient()->request('GET', '/api/admin/reports/'.$key.'?locale=xx', ['auth_bearer' => $secret]);
            self::assertProblemJson(403);
        }

        self::createClient()->request('GET', '/api/admin/reports/unknown', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/reports/unknown', ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
    }

    public function testInvalidParametersAre400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach ([
            'missing_translations',
            'missing_translations?locale=',
            'missing_translations?locale=xx',
            'missing_translations?locale[]=fr',
            'missing_translations?locale=fr&under=abc',
            'missing_translations?locale=fr&compareFields=yes',
            'unpublished_parents?under=0',
            'unpublished_parents?nodeType[a]=Page',
            'documents_without_metadata?locale=xx',
            'missing_required_content?locale=xx',
            'missing_required_content?under=abc',
            'missing_required_content?nodeType[a]=Page',
            'missing_seo_metadata?locale=xx',
            'missing_seo_metadata?locale[]=en',
            'missing_seo_metadata?under=0',
            'broken_references?under=abc',
            'broken_references?nodeType[a]=Page',
            'broken_markdown_links?locale=xx',
            'broken_markdown_links?locale[]=en',
            'broken_markdown_links?under=0',
            'unproposed_blocks?under=abc',
            'unproposed_blocks?nodeType[a]=BasicBlock',
        ] as $query) {
            self::createClient()->request('GET', '/api/admin/reports/'.$query, ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }
    }

    public function testMissingTranslations(): void
    {
        $pageLevel3 = $this->nodeId('page-level-3');
        $all = $this->members('/api/admin/reports/missing_translations?locale=fr', Persona::EDITOR);

        self::assertSame($this->expectedMissing('fr', null), $this->nodeIds($all));
        $item = $this->item($all, $pageLevel3);
        self::assertSame(['node', 'nodeName', 'nodeType', 'status', 'title', 'locales', 'nodeSource', 'emptyFields', 'identicalFields', 'updatedAt', 'defaultUpdatedAt'], array_keys($item));
        self::assertSame([
            'node' => $pageLevel3,
            'nodeName' => 'page-level-3',
            'nodeType' => 'Page',
            'status' => 'published',
            'title' => 'Page level 3',
            'locales' => ['en'],
            'nodeSource' => null,
            'emptyFields' => null,
            'identicalFields' => null,
            'updatedAt' => null,
            'defaultUpdatedAt' => $this->lastVersionDate($this->sourceId('page-level-3')),
        ], $item);
        // Compared fields: none for a node without node-source in `locale`.
        $compared = $this->item($this->members('/api/admin/reports/missing_translations?locale=fr&compareFields=true', Persona::EDITOR), $pageLevel3);
        self::assertSame([[], []], [$compared['emptyFields'], $compared['identicalFields']]);

        // Every node has its default translation.
        $en = $this->members('/api/admin/reports/missing_translations?locale=en', Persona::EDITOR);
        self::assertSame($this->expectedMissing('en', null), $this->nodeIds($en));
        self::assertNotContains($pageLevel3, $this->nodeIds($en));

        $pages = $this->members('/api/admin/reports/missing_translations?locale=fr&nodeType[]=Page', Persona::EDITOR);
        self::assertContains($pageLevel3, $this->nodeIds($pages));
        self::assertSame(['Page'], array_values(array_unique(array_column($pages, 'nodeType'))));
    }

    /**
     * With `compareFields=true`, a node-source in `locale` is reported when a translatable field the
     * user may view is empty while filled in the default translation (`emptyFields`), or holds the
     * same value as in the default translation (`identicalFields`). Untranslatable fields are never
     * compared. Without it, only nodes without node-source in `locale` are reported.
     */
    public function testMissingTranslationsComparesFields(): void
    {
        $uri = '/api/admin/reports/missing_translations?locale=fr&compareFields=true';
        $pageLevel3 = $this->nodeId('page-level-3');
        $english = $this->sourceId('page-level-3');
        $this->update('nodes_sources', $english, ['over_title' => 'Over title', 'color' => '#ff0000']);
        $content = $this->connection()->fetchOne('SELECT content FROM nodes_sources WHERE id = ?', [$english]);
        self::assertIsString($content);
        self::assertNotSame('', trim($content));

        $em = $this->em();
        $node = $em->find(Node::class, $pageLevel3);
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $source = (new NSPage($node, $french))->setSubTitle('Sous-titre')->setContent($content)->setEmailTest('test@example.test')->setColor('#ff0000');
        $source->setTitle('Page niveau 3');
        $em->persist($source);
        $em->flush();
        $frenchSource = (int) $source->getId();
        $this->created['nodes_sources'][] = $frenchSource;

        $report = $this->members($uri, Persona::EDITOR);
        self::assertSame([
            'node' => $pageLevel3,
            'nodeName' => 'page-level-3',
            'nodeType' => 'Page',
            'status' => 'published',
            'title' => 'Page level 3',
            'locales' => ['en', 'fr'],
            'nodeSource' => $frenchSource,
            'emptyFields' => ['over_title'],
            'identicalFields' => ['content'],
            'updatedAt' => $this->lastVersionDate($frenchSource),
            'defaultUpdatedAt' => $this->lastVersionDate($english),
        ], $this->item($report, $pageLevel3));
        self::assertNotNull($this->item($report, $pageLevel3)['updatedAt']);
        // Exact total, sorted by id.
        self::assertSame(\count($this->expectedMissing('fr', null)) + 1, $this->get($uri.'&itemsPerPage=1', Persona::EDITOR)['hydra:totalItems']);
        $ids = $this->nodeIds($report);
        $sorted = $ids;
        sort($sorted);
        self::assertSame($sorted, $ids);
        self::assertContains($pageLevel3, $this->nodeIds($this->members($uri.'&nodeType[]=Page&under='.$this->nodeId('page-level-2'), Persona::EDITOR_CHROOTED)));
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri.'&nodeType[]=BasicBlock', Persona::EDITOR)));
        // The default translation is not compared with itself.
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members('/api/admin/reports/missing_translations?locale=en&compareFields=true', Persona::EDITOR)));
        // Fields are compared on demand only.
        foreach (['', '&compareFields=false'] as $query) {
            $default = $this->members('/api/admin/reports/missing_translations?locale=fr'.$query, Persona::EDITOR);
            self::assertSame($this->expectedMissing('fr', null), $this->nodeIds($default));
            self::assertSame([null], array_values(array_unique(array_column($default, 'emptyFields'))));
        }

        // Translated: no longer reported.
        $this->connection()->update('nodes_sources', ['content' => 'Contenu', 'over_title' => 'Surtitre'], ['id' => $frenchSource]);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));
    }

    public function testDeletedNodesAreNotReported(): void
    {
        $pageLevel5 = $this->nodeId('page-level-5');
        $uri = '/api/admin/reports/missing_translations?locale=fr&under='.$this->nodeId(PersonaStory::CHROOT_NODE_NAME);
        self::assertContains($pageLevel5, $this->nodeIds($this->members($uri, Persona::EDITOR)));

        $this->setStatus('page-level-5', NodeStatus::DELETED);

        self::assertNotContains($pageLevel5, $this->nodeIds($this->members($uri, Persona::EDITOR)));
    }

    /**
     * Node reports stop at the chroot and its descendants; `under` restricts them to a readable
     * subtree, and is a 404 outside the chroot.
     */
    public function testChrootAndUnderScopeNodeReports(): void
    {
        $chroot = $this->nodeId(PersonaStory::CHROOT_NODE_NAME);
        $chrooted = $this->members('/api/admin/reports/missing_translations?locale=fr', Persona::EDITOR_CHROOTED);

        self::assertSame($this->expectedMissing('fr', $chroot), $this->nodeIds($chrooted));
        self::assertNotContains($this->nodeId('page-level-1'), $this->nodeIds($chrooted));
        self::assertSame($this->nodeIds($chrooted), $this->nodeIds($this->members('/api/admin/reports/missing_translations?locale=fr&under='.$chroot, Persona::EDITOR)));

        $pageLevel4 = $this->nodeId('page-level-4');
        self::assertSame([$pageLevel4, $this->nodeId('page-level-5')], $this->nodeIds($this->members('/api/admin/reports/missing_translations?locale=fr&under='.$pageLevel4, Persona::EDITOR_CHROOTED)));

        $secret = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];
        foreach ([$this->nodeId('page-level-1'), \PHP_INT_MAX] as $under) {
            foreach (['missing_translations?locale=fr&under=', 'unpublished_parents?under=', 'missing_required_content?under=', 'missing_seo_metadata?under=', 'broken_references?under=', 'broken_markdown_links?under=', 'unproposed_blocks?under='] as $query) {
                self::createClient()->request('GET', '/api/admin/reports/'.$query.$under, ['auth_bearer' => $secret]);
                self::assertProblemJson(404);
            }
        }
    }

    public function testUnpublishedParents(): void
    {
        $uri = '/api/admin/reports/unpublished_parents';
        $before = $this->nodeIds($this->members($uri, Persona::EDITOR));
        [$pageLevel2, $pageLevel3, $pageLevel4, $pageLevel5] = array_map($this->nodeId(...), ['page-level-2', 'page-level-3', 'page-level-4', 'page-level-5']);
        self::assertSame([], array_intersect([$pageLevel2, $pageLevel3, $pageLevel4, $pageLevel5], $before));

        // Only the parent is checked: page-level-5 (under a published parent) is not listed.
        $this->setStatus('page-level-3', NodeStatus::DRAFT);
        $report = $this->members($uri, Persona::EDITOR);
        self::assertSame([...$before, $pageLevel4], $this->nodeIds($report));
        self::assertSame(['node' => $pageLevel4, 'nodeName' => 'page-level-4', 'nodeType' => 'Page', 'title' => 'Page level 4', 'status' => 'published', 'parent' => ['id' => $pageLevel3, 'status' => 'draft']], $this->item($report, $pageLevel4));
        self::assertContains($pageLevel4, $this->nodeIds($this->members($uri, Persona::EDITOR_CHROOTED)));
        self::assertSame([$pageLevel4], $this->nodeIds($this->members($uri.'?under='.$pageLevel3, Persona::EDITOR)));
        self::assertSame([], $this->nodeIds($this->members($uri.'?nodeType[]=BasicBlock&under='.$pageLevel3, Persona::EDITOR)));

        // A deleted node is not listed, a node under a deleted parent is.
        $this->setStatus('page-level-4', NodeStatus::DELETED);
        $report = $this->members($uri, Persona::EDITOR);
        self::assertNotContains($pageLevel4, $this->nodeIds($report));
        self::assertSame(['id' => $pageLevel4, 'status' => 'deleted'], $this->item($report, $pageLevel5)['parent']);

        // A parent outside the chroot is not revealed.
        $this->setStatus('page-level-1', NodeStatus::DRAFT);
        self::assertContains($pageLevel2, $this->nodeIds($this->members($uri, Persona::EDITOR)));
        self::assertNotContains($pageLevel2, $this->nodeIds($this->members($uri, Persona::EDITOR_CHROOTED)));
    }

    /**
     * Same filtering as the documents collection: raw copies are never listed, custom form
     * answer attachments only with ROLE_ACCESS_CUSTOMFORMS.
     */
    public function testDocumentsWithoutMetadata(): void
    {
        $complete = $this->createDocument(['en' => ['Description', 'Copyright']]);
        $noCopyright = $this->createDocument(['en' => ['Description', null], 'fr' => ['Description', 'Copyright']]);
        $blankDescription = $this->createDocument(['en' => ['  ', 'Copyright']]);
        $untranslated = $this->createDocument([], private: true);
        $this->createDocument([], raw: true);
        $attachment = $this->attachToAnswer($this->createDocument([], private: true));

        $editor = $this->documentReport('', Persona::EDITOR);
        self::assertSame([
            $noCopyright => ['copyright'],
            $blankDescription => ['description'],
            $untranslated => ['description', 'copyright'],
        ], array_column($editor, 'missing', 'id'));
        self::assertSame(['id', 'label', 'filename', 'missing'], array_keys($editor[0]));
        self::assertSame($this->token.'_1.bin', $editor[0]['filename']);
        self::assertSame($this->token.'_1.bin', $editor[0]['label']);

        self::assertSame($editor, $this->documentReport('locale=en', Persona::EDITOR));
        self::assertSame([$noCopyright, $blankDescription, $untranslated, $attachment], array_column($this->documentReport('', Persona::ADMIN), 'id'));
        self::assertSame([
            $complete => ['description', 'copyright'],
            $blankDescription => ['description', 'copyright'],
            $untranslated => ['description', 'copyright'],
        ], array_column($this->documentReport('locale=fr', Persona::EDITOR), 'missing', 'id'));
    }

    /**
     * Fixture pages fill their required text field (`sub_title`) but no required relation; the
     * home page references page-level-2. `children` (children-nodes) is never checked.
     */
    public function testMissingRequiredContent(): void
    {
        $uri = '/api/admin/reports/missing_required_content';
        $pageLevel3 = $this->nodeId('page-level-3');
        $source3 = $this->sourceId('page-level-3');
        $all = $this->members($uri, Persona::EDITOR);

        self::assertSame([
            'node' => $pageLevel3,
            'nodeSource' => $source3,
            'locale' => 'en',
            'title' => 'Page level 3',
            'nodeType' => 'Page',
            'status' => 'published',
            'fields' => ['images', 'node_references', 'users', 'folder_references', 'main_user'],
        ], $this->item($all, $pageLevel3));
        self::assertNotContains('node_references', $this->item($all, $this->nodeId('page-level-1'))['fields']);
        $order = array_map(fn (array $item) => [$item['node'], $item['nodeSource']], $all);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);

        // A blank required text field is missing, a document fills a required documents field.
        $this->update('nodes_sources', $source3, ['sub_title' => '  ']);
        $this->attachDocument($source3, 'images');
        self::assertSame(
            ['sub_title', 'node_references', 'users', 'folder_references', 'main_user'],
            $this->item($this->members($uri.'?nodeType[]=Page', Persona::EDITOR), $pageLevel3)['fields'],
        );

        // More references than maxLength (1).
        $alias = (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE nodetype_name = ?', ['AliasBlock']);
        self::assertNotContains($alias, $this->nodeIds($all));
        $this->relate($alias, (int) $this->connection()->fetchOne('SELECT MAX(id) FROM nodes WHERE nodetype_name = ?', ['BasicBlock']), 'block');
        self::assertSame([[$alias, ['block']]], array_map(
            fn (array $item) => [$item['node'], $item['fields']],
            $this->members($uri.'?nodeType[]=AliasBlock', Persona::EDITOR),
        ));

        // Only node-sources in `locale`: fixture nodes only have their default translation.
        self::assertSame(['en'], array_values(array_unique(array_column($this->members($uri.'?locale=en', Persona::EDITOR), 'locale'))));
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri.'?locale=fr', Persona::EDITOR)));

        // Deleted nodes are not reported.
        $this->setStatus('page-level-3', NodeStatus::DELETED);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));
    }

    /**
     * Nodes outside the chroot are not reported, fields the user may not view are neither listed
     * nor counted: custom-form fields need ROLE_ACCESS_CUSTOMFORMS.
     */
    public function testMissingRequiredContentScope(): void
    {
        $uri = '/api/admin/reports/missing_required_content';
        $chrooted = $this->members($uri, Persona::EDITOR_CHROOTED);
        self::assertNotContains($this->nodeId('page-level-1'), $this->nodeIds($chrooted));
        self::assertContains($this->nodeId('page-level-3'), $this->nodeIds($chrooted));
        self::assertSame($this->members($uri.'?under='.$this->nodeId(PersonaStory::CHROOT_NODE_NAME), Persona::EDITOR), $chrooted);

        // page-level-5 gets every required relation.
        $pageLevel5 = $this->nodeId('page-level-5');
        $source5 = $this->sourceId('page-level-5');
        $userId = (int) $this->connection()->fetchOne('SELECT id FROM users WHERE username = ?', [Persona::EDITOR->username()]);
        $this->attachDocument($source5, 'images');
        $this->relate($pageLevel5, $this->nodeId('page-level-4'), 'node_references');
        $this->insert('positioned_page_user', ['node_source_id' => $source5, 'user_id' => $userId, 'position' => 1]);
        $this->connection()->insert('page_folder_references', ['page_id' => $source5, 'folder_references_id' => $this->createFolder()]);
        $this->update('nodes_sources', $source5, ['main_user_id' => $userId]);
        $uri .= '?under='.$pageLevel5;
        self::assertSame(0, $this->get($uri, Persona::ADMIN)['hydra:totalItems']);

        // Two custom forms, one at most.
        $this->attachCustomForm($pageLevel5, 'custom_form');
        $this->attachCustomForm($pageLevel5, 'custom_form');
        self::assertSame([[$pageLevel5, ['custom_form']]], array_map(
            fn (array $item) => [$item['node'], $item['fields']],
            $this->members($uri, Persona::ADMIN),
        ));
        self::assertSame(0, $this->get($uri, Persona::EDITOR)['hydra:totalItems']);
    }

    /**
     * Fixture pages and articles have no meta title nor description, but a title and a content
     * long enough to be the meta-description fallback.
     */
    public function testMissingSeoMetadata(): void
    {
        $uri = '/api/admin/reports/missing_seo_metadata';
        $pageLevel3 = $this->nodeId('page-level-3');
        $source3 = $this->sourceId('page-level-3');
        $before = $this->members($uri, Persona::EDITOR);

        self::assertNotContains($pageLevel3, $this->nodeIds($before));
        // Not reachable: never reported.
        self::assertSame([], array_intersect(
            array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE nodetype_name = ?', ['BasicBlock'])),
            $this->nodeIds($before),
        ));
        // No meta-description fallback field.
        $container = $this->nodeId('articles');
        self::assertSame([
            'node' => $container,
            'nodeSource' => $this->sourceId('articles'),
            'locale' => 'en',
            'title' => 'Articles container',
            'nodeType' => 'ArticleContainer',
            'missing' => ['metaDescription'],
        ], $this->item($before, $container));

        // A meta-description of 20 characters or less is not used, nor replaced by the fallback.
        $this->update('nodes_sources', $source3, ['meta_description' => 'Too short']);
        self::assertSame(['metaDescription'], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['missing']);
        // Neither is a short fallback.
        $this->update('nodes_sources', $source3, ['meta_description' => '']);
        $this->update('nodes_sources', $source3, ['content' => 'Short content']);
        self::assertSame(['metaDescription'], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['missing']);
        $this->update('nodes_sources', $source3, ['meta_description' => 'A meta-description long enough']);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));

        // Without meta title, the title is the fallback.
        $this->update('nodes_sources', $source3, ['title' => ' ']);
        self::assertSame(['metaTitle'], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['missing']);
        $this->update('nodes_sources', $source3, ['meta_title' => 'Meta title']);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));

        // Only published node-sources open to search engines, in `locale`.
        $this->update('nodes_sources', $source3, ['meta_title' => '']);
        self::assertContains($pageLevel3, $this->nodeIds($this->members($uri.'?locale=en&nodeType[]=Page', Persona::EDITOR)));
        self::assertSame([], $this->nodeIds($this->members($uri.'?locale=en&nodeType[]=BasicBlock', Persona::EDITOR)));
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri.'?locale=fr', Persona::EDITOR)));
        $this->update('nodes_sources', $source3, ['no_index' => 1]);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));
        $this->update('nodes_sources', $source3, ['no_index' => 0]);
        $this->setStatus('page-level-3', NodeStatus::DRAFT);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));

        // Nodes outside the chroot are not reported.
        $this->update('nodes_sources', $this->sourceId('page-level-1'), ['meta_description' => 'Too short']);
        self::assertContains($this->nodeId('page-level-1'), $this->nodeIds($this->members($uri, Persona::EDITOR)));
        self::assertNotContains($this->nodeId('page-level-1'), $this->nodeIds($this->members($uri, Persona::EDITOR_CHROOTED)));
        self::assertNotContains($container, $this->nodeIds($this->members($uri, Persona::EDITOR_CHROOTED)));
    }

    /**
     * Fixture references: the home page, the section menu link and the fields test node reference
     * page-level-2 (all outside the chroot of the chrooted personas).
     */
    public function testBrokenReferences(): void
    {
        $uri = '/api/admin/reports/broken_references';
        [$home, $pageLevel2, $sectionLink, $fields] = array_map($this->nodeId(...), ['page-level-1', 'page-level-2', $this->nodeName('Section link'), $this->nodeName('Fields test node')]);
        self::assertSame([], $this->referencesTo($this->members($uri, Persona::EDITOR), $pageLevel2));

        $this->setStatus('page-level-2', NodeStatus::DRAFT);
        $report = $this->members($uri, Persona::EDITOR);
        self::assertSame([
            ['node' => $home, 'nodeType' => 'Page', 'title' => 'Page level 1', 'status' => 'published', 'field' => 'node_references', 'target' => ['id' => $pageLevel2, 'status' => 'draft']],
            ['node' => $sectionLink, 'nodeType' => 'MenuLink', 'title' => 'Section link', 'status' => 'published', 'field' => 'link_internal_reference', 'target' => ['id' => $pageLevel2, 'status' => 'draft']],
            ['node' => $fields, 'nodeType' => 'Fields', 'title' => 'Fields test node', 'status' => 'published', 'field' => 'node_references', 'target' => ['id' => $pageLevel2, 'status' => 'draft']],
        ], $this->referencesTo($report, $pageLevel2));
        $order = array_map(fn (array $item) => [$item['node'], $item['field']], $report);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertSame([$sectionLink], array_column($this->referencesTo($this->members($uri.'?nodeType[]=MenuLink', Persona::EDITOR), $pageLevel2), 'node'));
        // Sources outside the chroot are not reported.
        self::assertSame([], $this->referencesTo($this->members($uri, Persona::EDITOR_CHROOTED), $pageLevel2));

        // An unpublished target only breaks a published source.
        $this->setStatus('page-level-1', NodeStatus::DRAFT);
        self::assertSame([$sectionLink, $fields], array_column($this->referencesTo($this->members($uri, Persona::EDITOR), $pageLevel2), 'node'));
        // A deleted target breaks any source, a deleted source is not reported.
        $this->setStatus('page-level-2', NodeStatus::DELETED);
        $report = $this->referencesTo($this->members($uri, Persona::EDITOR), $pageLevel2);
        self::assertSame([$home, $sectionLink, $fields], array_column($report, 'node'));
        self::assertSame(['id' => $pageLevel2, 'status' => 'deleted'], $report[0]['target']);
        $this->setStatus('page-level-1', NodeStatus::DELETED);
        self::assertSame([$sectionLink, $fields], array_column($this->referencesTo($this->members($uri, Persona::EDITOR), $pageLevel2), 'node'));
    }

    /**
     * A target the user may not read (outside the chroot, or `under`) is neither listed nor counted.
     */
    public function testBrokenReferencesScope(): void
    {
        $uri = '/api/admin/reports/broken_references';
        [$pageLevel1, $pageLevel4, $pageLevel5] = array_map($this->nodeId(...), ['page-level-1', 'page-level-4', 'page-level-5']);
        $this->relate($pageLevel4, $pageLevel1, 'node_references');
        $this->relate($pageLevel4, $pageLevel5, 'node_references');
        $this->setStatus('page-level-1', NodeStatus::DRAFT);
        $this->setStatus('page-level-5', NodeStatus::DRAFT);

        $targets = fn (array $items) => array_map(
            fn (array $item) => $item['target']['id'],
            array_values(array_filter($items, fn (array $item) => $pageLevel4 === $item['node'])),
        );
        self::assertSame([$pageLevel1, $pageLevel5], $targets($this->members($uri, Persona::EDITOR)));
        $chrooted = $this->members($uri, Persona::EDITOR_CHROOTED);
        self::assertSame([$pageLevel5], $targets($chrooted));
        self::assertSame($this->members($uri.'?under='.$this->nodeId(PersonaStory::CHROOT_NODE_NAME), Persona::EDITOR), $chrooted);
        self::assertSame([$pageLevel5], $targets($this->members($uri.'?under='.$pageLevel4, Persona::ADMIN)));
    }

    /**
     * Root-relative links of Markdown fields, resolved as public paths (`/{locale}/{node name or
     * URL alias}`): images, code, external links, the home page and unknown paths are not checked.
     */
    public function testBrokenMarkdownLinks(): void
    {
        $uri = '/api/admin/reports/broken_markdown_links';
        [$pageLevel2, $pageLevel3, $pageLevel4] = array_map($this->nodeId(...), ['page-level-2', 'page-level-3', 'page-level-4']);
        $source3 = $this->sourceId('page-level-3');
        $this->insert('url_aliases', ['alias' => $this->token, 'ns_id' => $this->sourceId('page-level-2')]);
        $this->update('nodes_sources', $source3, ['content' => implode("\n\n", [
            'See [level 2](/page-level-2), [its alias](/en/'.$this->token.'?a=1#top), [again][ref] and [with format](/page-level-2.html).',
            '[French level 4](/fr/page-level-4), [level 4](/page-level-4 "Title"), [home](/), [nowhere](/no-such-page), [external](https://example.org/page-level-2).',
            '![image](/page-level-2) `[code](/page-level-2)`',
            '[ref]: /page-level-2',
        ])]);

        // Page-level-4 has no French node-source.
        $missing = ['field' => 'content', 'url' => '/fr/page-level-4', 'reason' => 'missingTranslation', 'target' => ['id' => $pageLevel4, 'status' => 'published']];
        self::assertSame([$missing], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['links']);

        $this->setStatus('page-level-2', NodeStatus::DRAFT);
        $unpublished = fn (string $url) => ['field' => 'content', 'url' => $url, 'reason' => 'unpublished', 'target' => ['id' => $pageLevel2, 'status' => 'draft']];
        self::assertSame([
            'node' => $pageLevel3,
            'nodeSource' => $source3,
            'locale' => 'en',
            'title' => 'Page level 3',
            'nodeType' => 'Page',
            'status' => 'published',
            'links' => [$unpublished('/page-level-2'), $unpublished('/en/'.$this->token.'?a=1#top'), $unpublished('/page-level-2'), $unpublished('/page-level-2.html'), $missing],
        ], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3));
        self::assertContains($pageLevel3, $this->nodeIds($this->members($uri.'?locale=en&nodeType[]=Page', Persona::EDITOR)));
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri.'?locale=fr', Persona::EDITOR)));
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri.'?nodeType[]=BasicBlock', Persona::EDITOR)));

        // An unpublished target only breaks a published source, a deleted one any source.
        $this->setStatus('page-level-3', NodeStatus::DRAFT);
        self::assertSame([$missing], $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['links']);
        $this->setStatus('page-level-2', NodeStatus::DELETED);
        self::assertSame(
            ['deleted', 'deleted', 'deleted', 'deleted', 'missingTranslation'],
            array_column($this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['links'], 'reason'),
        );
        // Public paths do not resolve an unavailable translation.
        $this->update('translations', (int) $this->connection()->fetchOne('SELECT id FROM translations WHERE locale = ?', ['fr']), ['available' => 0]);
        self::assertSame('unavailableTranslation', $this->item($this->members($uri, Persona::EDITOR), $pageLevel3)['links'][4]['reason']);
        $this->setStatus('page-level-3', NodeStatus::DELETED);
        self::assertNotContains($pageLevel3, $this->nodeIds($this->members($uri, Persona::EDITOR)));
    }

    /**
     * Sources and targets outside the chroot (or `under`) are neither listed nor counted.
     */
    public function testBrokenMarkdownLinksScope(): void
    {
        $uri = '/api/admin/reports/broken_markdown_links';
        $menuName = $this->nodeName('Main menu');
        [$pageLevel1, $pageLevel3, $menu, $pageLevel5] = array_map($this->nodeId(...), ['page-level-1', 'page-level-3', $menuName, 'page-level-5']);
        $this->update('nodes_sources', $this->sourceId('page-level-1'), ['content' => '[Four](/page-level-4)']);
        $this->update('nodes_sources', $this->sourceId('page-level-3'), ['content' => '[Menu](/'.$menuName.') and [five](/en/page-level-5)']);
        $this->setStatus('page-level-4', NodeStatus::DRAFT);
        $this->setStatus('page-level-5', NodeStatus::DRAFT);
        $this->setStatus($menuName, NodeStatus::DRAFT);

        $editor = $this->members($uri, Persona::EDITOR);
        self::assertSame(['/page-level-4'], array_column($this->item($editor, $pageLevel1)['links'], 'url'));
        self::assertSame([$menu, $pageLevel5], array_column(array_column($this->item($editor, $pageLevel3)['links'], 'target'), 'id'));

        $chrooted = $this->members($uri, Persona::EDITOR_CHROOTED);
        self::assertNotContains($pageLevel1, $this->nodeIds($chrooted));
        self::assertSame(['/en/page-level-5'], array_column($this->item($chrooted, $pageLevel3)['links'], 'url'));
        self::assertSame($this->members($uri.'?under='.$this->nodeId(PersonaStory::CHROOT_NODE_NAME), Persona::EDITOR), $chrooted);
    }

    /**
     * Blocks (nodes of a node-type that is not reachable) whose node-type is not proposed by their
     * parent: defaults of its `children-nodes` fields, then its stack types. Fixture blocks are all
     * proposed; pages under pages are not blocks.
     */
    public function testUnproposedBlocks(): void
    {
        $uri = '/api/admin/reports/unproposed_blocks';
        [$home, $group, $child] = [$this->nodeId('page-level-1'), $this->nodeId($this->nodeName('Feature group block')), $this->nodeId($this->nodeName('Feature child block'))];
        self::assertSame([], $this->members($uri, Persona::EDITOR));

        // A group block only proposes basic blocks.
        $this->update('nodes', $child, ['nodetype_name' => 'AliasBlock']);
        $item = ['node' => $child, 'nodeType' => 'AliasBlock', 'title' => 'Feature child block', 'status' => 'published', 'parent' => ['id' => $group, 'nodeType' => 'GroupBlock', 'status' => 'published'], 'proposedNodeTypes' => ['BasicBlock']];
        self::assertSame([$item], $this->members($uri, Persona::EDITOR));
        self::assertSame([$item], $this->members($uri.'?nodeType[]=AliasBlock&under='.$home, Persona::EDITOR));
        self::assertSame([], $this->members($uri.'?nodeType[]=BasicBlock', Persona::EDITOR));
        // A stack type of the parent is proposed too.
        $this->addStackType($group, 'AliasBlock');
        self::assertSame([], $this->members($uri, Persona::EDITOR));

        // A parent proposing nothing (Neutral has no children-nodes field) is not checked.
        $this->update('nodes', $child, ['nodetype_name' => 'BasicBlock']);
        $this->connection()->delete('stack_types', ['node_id' => $group]);
        $this->update('nodes', $group, ['nodetype_name' => 'Neutral']);
        self::assertSame([[$group, 'Neutral', $home]], array_map(fn (array $item) => [$item['node'], $item['nodeType'], $item['parent']['id']], $this->members($uri, Persona::EDITOR)));
        $this->addStackType($group, 'GroupBlock');
        self::assertSame(['GroupBlock'], $this->item($this->members($uri, Persona::EDITOR), $child)['proposedNodeTypes']);
    }

    /**
     * `allowedChildren` does not change what a parent proposes: a parent allowing none of its
     * proposed node-types is still checked against them.
     */
    public function testUnproposedBlocksIgnoreAllowedChildren(): void
    {
        [$group, $child] = [$this->nodeId($this->nodeName('Feature group block')), $this->nodeId($this->nodeName('Feature child block'))];
        $this->update('nodes', $child, ['nodetype_name' => 'AliasBlock']);
        $client = self::createClient();
        $client->disableReboot();
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        // Not reset between requests, unlike DecoratedNodeTypes cloned from it.
        self::getContainer()->get(NodeTypes::class)->get('GroupBlock')?->setAllowedChildren(['Page']);

        $items = $client->request('GET', '/api/admin/reports/unproposed_blocks', ['auth_bearer' => $secret])->toArray()['hydra:member'];
        self::assertSame([[$child, $group, ['BasicBlock']]], array_map(fn (array $item) => [$item['node'], $item['parent']['id'], $item['proposedNodeTypes']], $items));
    }

    /**
     * Blocks outside the chroot are not reported, nor are blocks whose parent is outside it.
     */
    public function testUnproposedBlocksScope(): void
    {
        $uri = '/api/admin/reports/unproposed_blocks';
        [$pageLevel1, $pageLevel2, $pageLevel3, $pageLevel4] = array_map($this->nodeId(...), ['page-level-1', 'page-level-2', 'page-level-3', 'page-level-4']);
        $this->update('nodes', $pageLevel2, ['nodetype_name' => 'MenuLink']);
        $this->update('nodes', $pageLevel4, ['nodetype_name' => 'MenuLink']);

        $parents = fn (array $items) => array_map(fn (array $item) => [$item['node'], $item['parent']['id']], $items);
        self::assertSame([[$pageLevel2, $pageLevel1], [$pageLevel4, $pageLevel3]], $parents($this->members($uri, Persona::EDITOR)));
        $chrooted = $this->members($uri, Persona::EDITOR_CHROOTED);
        self::assertSame([[$pageLevel4, $pageLevel3]], $parents($chrooted));
        self::assertSame($chrooted, $this->members($uri.'?under='.$pageLevel2, Persona::EDITOR));
    }

    /**
     * `counts=true` counts each granted report as running it would (same parameters, chroot), a
     * report that cannot run with the parameters counting null; refused reports are left out.
     */
    public function testCounts(): void
    {
        self::assertSame([], $this->get('/api/admin/reports?counts=true', Persona::BACKEND_MINIMAL)['hydra:member']);

        $counts = $this->counts('', Persona::EDITOR);
        self::assertSame(self::REPORTS, array_keys($counts));
        self::assertNull($counts['missing_translations'], '"locale" is required.');
        foreach (array_diff(self::REPORTS, ['missing_translations']) as $key) {
            self::assertSame($this->total('/api/admin/reports/'.$key, Persona::EDITOR), $counts[$key], $key);
        }

        $chroot = $this->nodeId(PersonaStory::CHROOT_NODE_NAME);
        self::assertSame(\count($this->expectedMissing('fr', null)), $this->counts('locale=fr', Persona::EDITOR)['missing_translations']);
        $chrooted = $this->counts('locale=fr', Persona::EDITOR_CHROOTED);
        self::assertSame(\count($this->expectedMissing('fr', $chroot)), $chrooted['missing_translations']);
        foreach (self::REPORTS as $key) {
            self::assertSame($this->total('/api/admin/reports/'.$key.'?locale=fr', Persona::EDITOR_CHROOTED), $chrooted[$key], $key);
        }

        // A node outside the chroot is no 404: node reports count null, as for an unknown node.
        foreach ([$this->nodeId('page-level-1'), \PHP_INT_MAX] as $under) {
            $outside = $this->counts('under='.$under, Persona::EDITOR_CHROOTED);
            self::assertSame(['documents_without_metadata'], array_keys(array_filter($outside, fn (?int $count) => null !== $count)));
        }

        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        self::createClient()->request('GET', '/api/admin/reports?counts=yes', ['auth_bearer' => $secret]);
        self::assertProblemJson(400);
    }

    public function testPagination(): void
    {
        $expected = $this->expectedMissing('fr', null);
        $page = $this->get('/api/admin/reports/missing_translations?locale=fr&itemsPerPage=2&page=2', Persona::EDITOR);

        self::assertSame(\count($expected), $page['hydra:totalItems']);
        self::assertSame(\array_slice($expected, 2, 2), $this->nodeIds($page['hydra:member']));
        self::assertSame('/api/admin/reports/missing_translations?itemsPerPage=2&locale=fr&page=1', $page['hydra:view']['hydra:previous']);
    }

    public function testReadOnlyTokenRunsReports(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/reports/unpublished_parents', [
            'auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY),
        ]);

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('hydra:totalItems', $response->toArray());
    }

    /**
     * Ids of the nodes (deleted excluded) of the subtree of `$ancestorId` (every node when null)
     * without node-source in the locale, sorted.
     *
     * @return list<int>
     */
    private function expectedMissing(string $locale, ?int $ancestorId): array
    {
        $ids = null === $ancestorId
            ? 'SELECT id FROM nodes'
            : 'WITH RECURSIVE subtree (id) AS (SELECT id FROM nodes WHERE id = '.$ancestorId.' UNION ALL SELECT n.id FROM nodes n INNER JOIN subtree s ON n.parent_node_id = s.id) SELECT id FROM subtree';

        return array_map(intval(...), $this->connection()->fetchFirstColumn(
            'SELECT n.id FROM nodes n WHERE n.status <= 40 AND n.id IN ('.$ids.') AND NOT EXISTS (
                SELECT 1 FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.node_id = n.id AND t.locale = ?
            ) ORDER BY n.id',
            [$locale],
        ));
    }

    /**
     * Date of the latest version of a page node-source, as serialized.
     */
    private function lastVersionDate(int $sourceId): ?string
    {
        $date = $this->connection()->fetchOne(
            'SELECT logged_at FROM user_log_entries WHERE object_id = ? AND object_class = ? ORDER BY version DESC LIMIT 1',
            [(string) $sourceId, NSPage::class],
        );

        return false !== $date && null !== $date ? (new \DateTimeImmutable((string) $date))->format(\DateTimeInterface::ATOM) : null;
    }

    /**
     * Items of the documents report about the documents of the test.
     *
     * @return list<array<string, mixed>>
     */
    private function documentReport(string $query, Persona $persona): array
    {
        return array_values(array_filter(
            $this->members('/api/admin/reports/documents_without_metadata'.('' !== $query ? '?'.$query : ''), $persona),
            fn (array $item) => str_starts_with($item['filename'], $this->token),
        ));
    }

    /**
     * Counts of the reports by key (`counts=true`), every one below the cap.
     *
     * @return array<string, int|null>
     */
    private function counts(string $query, Persona $persona): array
    {
        $counts = [];
        foreach ($this->get('/api/admin/reports?counts=true'.('' !== $query ? '&'.$query : ''), $persona)['hydra:member'] as $report) {
            self::assertSame(null !== $report['count'] ? false : null, $report['capped']);
            $counts[$report['key']] = $report['count'];
        }

        return $counts;
    }

    private function total(string $uri, Persona $persona): int
    {
        return $this->get($uri.(str_contains($uri, '?') ? '&' : '?').'itemsPerPage=1', $persona)['hydra:totalItems'];
    }

    /**
     * Every item of a report, all pages walked.
     *
     * @return list<array<string, mixed>>
     */
    private function members(string $uri, Persona $persona): array
    {
        $items = [];
        $total = null;
        for ($page = 1; null === $total || ($page - 1) * 50 < $total; ++$page) {
            $response = $this->get($uri.(str_contains($uri, '?') ? '&' : '?').'itemsPerPage=50&page='.$page, $persona);
            $total = $response['hydra:totalItems'];
            $items = [...$items, ...$response['hydra:member']];
        }
        self::assertCount($total, $items);

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<int>
     */
    private function nodeIds(array $items): array
    {
        return array_column($items, 'node');
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    private function item(array $items, int $nodeId): array
    {
        foreach ($items as $item) {
            if ($nodeId === $item['node']) {
                return $item;
            }
        }
        self::fail(\sprintf('Node %d is not reported.', $nodeId));
    }

    /**
     * Items of the broken references report targeting the node.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function referencesTo(array $items, int $targetId): array
    {
        return array_values(array_filter($items, fn (array $item) => $targetId === $item['target']['id']));
    }

    private function setStatus(string $nodeName, NodeStatus $status): void
    {
        $id = $this->nodeId($nodeName);
        $this->statuses[$id] ??= (int) $this->connection()->fetchOne('SELECT status FROM nodes WHERE id = ?', [$id]);
        $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [$status->value, $id]);
    }

    /**
     * Node-source id of the node in a locale.
     */
    private function sourceId(string $nodeName, string $locale = 'en'): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT ns.id FROM nodes_sources ns INNER JOIN nodes n ON n.id = ns.node_id INNER JOIN translations t ON t.id = ns.translation_id WHERE n.node_name = ? AND t.locale = ?',
            [$nodeName, $locale],
        );
    }

    /**
     * Updates columns of a row, restored by tearDown().
     *
     * @param array<string, mixed> $values
     */
    private function update(string $table, int $id, array $values): void
    {
        foreach (array_keys($values) as $column) {
            if (!\array_key_exists($column, $this->originals[$table][$id] ?? [])) {
                $this->originals[$table][$id][$column] = $this->connection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$id]);
            }
        }
        $this->connection()->update($table, $values, ['id' => $id]);
    }

    /**
     * Inserts a row deleted by tearDown().
     *
     * @param array<string, mixed> $values
     */
    private function insert(string $table, array $values): void
    {
        $this->connection()->insert($table, $values);
        $this->created[$table][] = (int) $this->connection()->lastInsertId();
    }

    private function addStackType(int $nodeId, string $nodeTypeName): void
    {
        $this->connection()->insert('stack_types', ['node_id' => $nodeId, 'nodetype_name' => $nodeTypeName]);
        $this->stackTypeNodes[] = $nodeId;
    }

    private function relate(int $nodeId, int $referencedId, string $fieldName): void
    {
        $this->insert('nodes_to_nodes', ['node_a_id' => $nodeId, 'node_b_id' => $referencedId, 'field_name' => $fieldName, 'position' => 99]);
    }

    /**
     * Attaches a new document to a node-source field (removed with the document).
     */
    private function attachDocument(int $sourceId, string $fieldName): void
    {
        $this->connection()->insert('nodes_sources_documents', [
            'ns_id' => $sourceId,
            'document_id' => $this->createDocument([]),
            'field_name' => $fieldName,
            'position' => 1,
        ]);
    }

    /**
     * Attaches a new custom form to a node field (removed with the custom form).
     */
    private function attachCustomForm(int $nodeId, string $fieldName): void
    {
        $customForm = (new CustomForm())->setDisplayName('Report '.$this->token.' '.\count($this->created['custom_forms']));
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created['custom_forms'][] = (int) $customForm->getId();
        $this->connection()->insert('nodes_custom_forms', [
            'node_id' => $nodeId,
            'custom_form_id' => $customForm->getId(),
            'field_name' => $fieldName,
            'position' => 1,
        ]);
    }

    private function createFolder(): int
    {
        $folder = (new Folder())->setFolderName($this->token.'-folder');
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created['folders'][] = (int) $folder->getId();

        return (int) $folder->getId();
    }

    /**
     * @param array<string, array{string|null, string|null}> $translations description and copyright by locale
     */
    private function createDocument(array $translations, bool $private = false, bool $raw = false): int
    {
        $em = $this->em();
        $document = (new Document())
            ->setFilename($this->token.'_'.\count($this->created['documents']).'.bin')
            ->setMimeType('application/octet-stream')
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw);
        $em->persist($document);
        foreach ($translations as $locale => [$description, $copyright]) {
            $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
            self::assertNotNull($translation);
            $em->persist((new DocumentTranslation())
                ->setDocument($document)
                ->setTranslation($translation)
                ->setDescription($description)
                ->setCopyright($copyright));
        }
        $em->flush();
        $this->created['documents'][] = (int) $document->getId();

        return (int) $document->getId();
    }

    /**
     * Attaches the document to the answer of a new custom form.
     */
    private function attachToAnswer(int $documentId): int
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Attachment '.$this->token);
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($em->getReference(Document::class, $documentId));
        $em->persist($attribute);
        $em->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $documentId;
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

    /**
     * Node name of the fixture node-source with this title (node names of unreachable node-types
     * are generated).
     */
    private function nodeName(string $title): string
    {
        $nodeName = $this->connection()->fetchOne('SELECT n.node_name FROM nodes n INNER JOIN nodes_sources ns ON ns.node_id = n.id WHERE ns.title = ?', [$title]);
        self::assertIsString($nodeName);

        return $nodeName;
    }

    private function nodeId(string $nodeName): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [$nodeName]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
