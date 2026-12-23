<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes/export/csv`: the node-sources of the nodes the node listing returns (same filters, chroot
 * included) as CSV, as the back-office node and search exports, fields the user may not view left out and formulas
 * escaped.
 */
final class NodeCsvExportTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string URI = '/api/admin/nodes/export/csv';

    public function testSearchRightIsRequired(): void
    {
        self::createClient()->request('GET', self::URI);
        self::assertProblemJson(401);
        $this->export(Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
        $this->export(Persona::EDITOR, ['locale' => 'xx']);
        self::assertProblemJson(400);
    }

    /**
     * The children of a node (`parent`, the back-office node export) in one language, as a streamed attachment.
     */
    public function testChildrenExport(): void
    {
        $parent = $this->nodeId('Page level 1');
        foreach ([[], ['Accept' => 'text/csv']] as $headers) {
            $response = $this->export(Persona::EDITOR, ['parent' => $parent, 'locale' => 'en'], $headers);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('content-type', 'text/csv; charset=UTF-8');
            self::assertStringStartsWith('attachment; filename=nodes_', $response->getHeaders()['content-disposition'][0] ?? '');
        }
        $csv = $response->getContent();
        self::assertContains('title', self::header($csv));
        self::assertStringContainsString('Page level 2', $csv);
        self::assertStringNotContainsString('Page level 1', $csv);

        // A search: node-type and the other filters of /api/admin/nodes.
        $csv = $this->export(Persona::EDITOR, ['nodeType' => 'Fields', 'locale' => 'en'])->getContent();
        self::assertStringContainsString('Fields test node', $csv);
        self::assertStringNotContainsString('Page level 2', $csv);
    }

    /**
     * `under` exports a whole subtree, in the order of the listing.
     */
    public function testSubtreeExportSortedByTitle(): void
    {
        $csv = $this->export(Persona::EDITOR, ['under' => $this->nodeId('Page level 2'), 'locale' => 'en', 'missingLocale' => 'fr', 'order' => ['title' => 'desc']])->getContent();
        self::assertSame(1, preg_match('/Page level 5.*Page level 4.*Page level 3.*Page level 2/s', $csv));
        self::assertStringNotContainsString('Page level 1', $csv);

        $this->export(Persona::EDITOR_CHROOTED, ['under' => $this->nodeId('Page level 1')]);
        self::assertProblemJson(404);
    }

    /**
     * `locale` restricts the node-sources to one language, every language without it.
     */
    public function testLocale(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $node = $em->find(Node::class, $this->nodeId('Page level 3'));
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $source = (new NSPage($node, $french))->setTitle('Page niveau 3');
        $em->persist($source);
        $em->flush();

        try {
            $parent = $this->nodeId('Page level 2');
            $csv = $this->export(Persona::EDITOR, ['parent' => $parent, 'locale' => 'fr'])->getContent();
            self::assertStringContainsString('Page niveau 3', $csv);
            self::assertStringNotContainsString('Page level 3', $csv);
            $csv = $this->export(Persona::EDITOR, ['parent' => $parent])->getContent();
            self::assertStringContainsString('Page niveau 3', $csv);
            self::assertStringContainsString('Page level 3', $csv);
        } finally {
            $this->connection()->executeStatement('DELETE FROM nodes_sources WHERE id = ?', [$source->getId()]);
        }
    }

    /**
     * Fields the user may not view (custom forms without ROLE_ACCESS_CUSTOMFORMS) are left out.
     */
    public function testHiddenFieldsAreLeftOut(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customForm = (new CustomForm())->setDisplayName('csv-export-'.uniqid());
        $em->persist($customForm);
        $em->persist((new NodesCustomForms($em->getReference(Node::class, $this->nodeId('Fields test node')), $customForm))
            ->setFieldName('custom_form')
            ->setPosition(1));
        $em->flush();

        try {
            $filters = ['nodeType' => 'Fields', 'locale' => 'en'];
            $admin = self::header($this->export(Persona::ADMIN, $filters)->getContent());
            self::assertNotSame([], array_filter($admin, fn (string $column) => str_starts_with($column, 'customForm')));
            $editor = self::header($this->export(Persona::EDITOR, $filters)->getContent());
            self::assertSame([], array_filter($editor, fn (string $column) => str_starts_with($column, 'customForm')));
            self::assertContains('subTitle', $editor);
        } finally {
            $this->connection()->executeStatement('DELETE FROM custom_forms WHERE id = ?', [$customForm->getId()]);
        }
    }

    public function testFormulasAreEscaped(): void
    {
        $this->connection()->executeStatement('UPDATE nodes_sources SET title = ? WHERE title = ?', ['=1+2 formula', 'Page level 3']);

        try {
            $csv = $this->export(Persona::EDITOR, ['search' => 'formula', 'locale' => 'en'])->getContent();
            self::assertStringContainsString("'=1+2 formula", $csv);
            self::assertStringNotContainsString(',=1+2', $csv);
        } finally {
            $this->connection()->executeStatement('UPDATE nodes_sources SET title = ? WHERE title = ?', ['Page level 3', '=1+2 formula']);
        }
    }

    /**
     * More node-sources than `roadiz_api.admin.csv_export_max_sources` (lowered in the test environment) are refused.
     */
    public function testTooLargeExportIs422(): void
    {
        $this->export(Persona::EDITOR);

        self::assertStringContainsString('20', (string) (self::assertProblemJson(422)['detail'] ?? ''));
    }

    /**
     * A chrooted user exports its chroot subtree only; a parent out of it is a 404.
     */
    public function testChrootIsRespected(): void
    {
        $this->export(Persona::EDITOR_CHROOTED, ['parent' => $this->nodeId('Page level 1')]);
        self::assertProblemJson(404);

        $csv = $this->export(Persona::EDITOR_CHROOTED, ['locale' => 'en'])->getContent();
        self::assertStringContainsString('Page level 2', $csv);
        self::assertStringContainsString('Page level 3', $csv);
        self::assertStringNotContainsString('Page level 1', $csv);
        self::assertStringNotContainsString('Draft article', $csv);
    }

    /**
     * @param array<string, scalar|array<string, string>> $query
     * @param array<string, string>                       $headers
     */
    private function export(Persona $persona, array $query = [], array $headers = []): ResponseInterface
    {
        return self::createClient()->request('GET', self::URI.([] !== $query ? '?'.http_build_query($query) : ''), [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => $headers,
        ]);
    }

    /**
     * @return list<string> the CSV columns
     */
    private static function header(string $csv): array
    {
        return array_map(strval(...), str_getcsv(strtok($csv, "\n") ?: '', ',', '"', ''));
    }

    private function nodeId(string $title): int
    {
        $id = $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ? ORDER BY id LIMIT 1', [$title]);
        self::assertNotFalse($id, $title.' node is missing: load fixtures first.');

        return (int) $id;
    }
}
