<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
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

    private const array REPORTS = ['documents_without_metadata', 'missing_translations', 'unpublished_parents'];

    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'custom_forms' => []];
    /** @var array<int, int> original statuses of the nodes changed by the test */
    private array $statuses = [];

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
        $types = ['ids' => ArrayParameterType::INTEGER];
        foreach (['custom_forms', 'documents'] as $table) {
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...array_reverse($this->created[$table])]], $types);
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
        self::assertSame(3, $list['hydra:totalItems']);
        self::assertSame(self::REPORTS, array_column($list['hydra:member'], 'key'));
        $report = $list['hydra:member'][1];
        self::assertSame(['@id', '@type', 'key', 'label', 'description', 'parameters'], array_keys($report));
        self::assertSame('AdminReport', $report['@type']);
        self::assertSame(['locale', 'under', 'nodeType[]'], array_column($report['parameters'], 'name'));
        self::assertSame([true, false, false], array_column($report['parameters'], 'required'));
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
            'unpublished_parents?under=0',
            'unpublished_parents?nodeType[a]=Page',
            'documents_without_metadata?locale=xx',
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
        self::assertSame(['node', 'nodeType', 'status', 'title', 'locales'], array_keys($item));
        self::assertSame(['node' => $pageLevel3, 'nodeType' => 'Page', 'status' => 'published', 'title' => 'Page level 3', 'locales' => ['en']], $item);

        // Every node has its default translation.
        $en = $this->members('/api/admin/reports/missing_translations?locale=en', Persona::EDITOR);
        self::assertSame($this->expectedMissing('en', null), $this->nodeIds($en));
        self::assertNotContains($pageLevel3, $this->nodeIds($en));

        $pages = $this->members('/api/admin/reports/missing_translations?locale=fr&nodeType[]=Page', Persona::EDITOR);
        self::assertContains($pageLevel3, $this->nodeIds($pages));
        self::assertSame(['Page'], array_values(array_unique(array_column($pages, 'nodeType'))));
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
            foreach (['missing_translations?locale=fr&under=', 'unpublished_parents?under='] as $query) {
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
        self::assertSame(['node' => $pageLevel4, 'nodeType' => 'Page', 'title' => 'Page level 4', 'status' => 'published', 'parent' => ['id' => $pageLevel3, 'status' => 'draft']], $this->item($report, $pageLevel4));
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

    private function setStatus(string $nodeName, NodeStatus $status): void
    {
        $id = $this->nodeId($nodeName);
        $this->statuses[$id] ??= (int) $this->connection()->fetchOne('SELECT status FROM nodes WHERE id = ?', [$id]);
        $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [$status->value, $id]);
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
