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
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/stats[?under={id}]`: node counts (by node-type, status, and node-sources by
 * locale) restricted to the nodes the user may list, and document counts by mime type restricted
 * to the documents the user may list. A section is null without its role.
 */
final class StatsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'custom_forms' => []];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apistats'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $types = ['ids' => ArrayParameterType::INTEGER];
        foreach (['custom_forms', 'documents'] as $table) {
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...array_reverse($this->created[$table])]], $types);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        self::createClient()->request('GET', '/api/admin/stats');
        self::assertProblemJson(401);
        self::createClient()->request('GET', '/api/admin/stats', ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
        self::assertProblemJson(401);
    }

    public function testSectionsNeedTheirRoles(): void
    {
        $stats = $this->get('/api/admin/stats', Persona::BACKEND_MINIMAL);

        self::assertSame(['@context', '@id', '@type', 'under', 'nodes', 'documents'], array_keys($stats));
        self::assertSame('/api/admin/stats', $stats['@id']);
        self::assertNull($stats['under']);
        self::assertNull($stats['nodes']);
        self::assertNull($stats['documents']);

        // `under` needs NodeVoter::READ: not revealed.
        self::createClient()->request('GET', '/api/admin/stats?under='.$this->chrootId(), ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertProblemJson(404);
    }

    public function testNodeCounts(): void
    {
        $stats = $this->get('/api/admin/stats', Persona::EDITOR);

        self::assertSame(['total', 'byNodeType', 'byStatus', 'sourcesByLocale'], array_keys($stats['nodes']));
        self::assertSame($this->expectedNodes(null), $stats['nodes']);
        self::assertSame(['total', 'byMimeType'], array_keys($stats['documents']));
    }

    /**
     * Every number only counts nodes the user may list: a chrooted user's counts stop at its
     * chroot and its descendants.
     */
    public function testChrootedCountsExcludeNodesOutsideTheChroot(): void
    {
        $chrooted = $this->get('/api/admin/stats', Persona::EDITOR_CHROOTED)['nodes'];
        $all = $this->get('/api/admin/stats', Persona::EDITOR)['nodes'];

        self::assertSame($this->expectedNodes($this->chrootId()), $chrooted);
        self::assertLessThan($all['total'], $chrooted['total']);
        // Blocks only live outside the chroot.
        self::assertContains('BasicBlock', array_column($all['byNodeType'], 'nodeType'));
        self::assertNotContains('BasicBlock', array_column($chrooted['byNodeType'], 'nodeType'));
        // `under` restricts an unchrooted user the same way.
        self::assertSame($chrooted, $this->get('/api/admin/stats?under='.$this->chrootId(), Persona::EDITOR)['nodes']);
    }

    public function testUnderRestrictsToTheSubtree(): void
    {
        $pageLevel4 = (int) $this->connection()->fetchOne("SELECT id FROM nodes WHERE node_name = 'page-level-4'");

        $stats = $this->get('/api/admin/stats?under='.$pageLevel4, Persona::EDITOR_CHROOTED);

        self::assertSame($pageLevel4, $stats['under']);
        self::assertSame($this->expectedNodes($pageLevel4), $stats['nodes']);
        self::assertSame(2, $stats['nodes']['total']);
    }

    public function testUnderOutsideTheChrootIs404(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'];
        $homeId = (int) $this->connection()->fetchOne("SELECT id FROM nodes WHERE node_name = 'page-level-1'");

        foreach ([(string) $homeId, (string) \PHP_INT_MAX] as $under) {
            self::createClient()->request('GET', '/api/admin/stats?under='.$under, ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
    }

    public function testInvalidUnderIs400(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        foreach (['under=abc', 'under=0', 'under[]=1'] as $query) {
            self::createClient()->request('GET', '/api/admin/stats?'.$query, ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }
    }

    public function testDeletedNodesAreNotCounted(): void
    {
        $pageLevel5 = (int) $this->connection()->fetchOne("SELECT id FROM nodes WHERE node_name = 'page-level-5'");
        $before = $this->get('/api/admin/stats?under='.$this->chrootId(), Persona::EDITOR)['nodes'];
        $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [NodeStatus::DELETED->value, $pageLevel5]);

        try {
            $after = $this->get('/api/admin/stats?under='.$this->chrootId(), Persona::EDITOR)['nodes'];
            self::assertSame($before['total'] - 1, $after['total']);
            self::assertNotContains('deleted', array_column($after['byStatus'], 'status'));
            self::assertSame(array_sum(array_column($before['sourcesByLocale'], 'count')) - 1, array_sum(array_column($after['sourcesByLocale'], 'count')));
        } finally {
            $this->connection()->executeStatement('UPDATE nodes SET status = ? WHERE id = ?', [NodeStatus::PUBLISHED->value, $pageLevel5]);
        }
    }

    /**
     * Same filtering as the documents collection: raw copies are never counted, custom form
     * answer attachments (and their derivatives) only with ROLE_ACCESS_CUSTOMFORMS.
     */
    public function testAttachmentsAreNotCounted(): void
    {
        $mimeType = 'application/x-'.$this->token;
        $this->createDocument($mimeType);
        $this->createDocument($mimeType, private: true);
        $attachment = $this->attachToAnswer($this->createDocument($mimeType, private: true));
        $this->createDocument($mimeType, original: $attachment);
        $this->createDocument($mimeType, raw: true);

        $editor = $this->get('/api/admin/stats', Persona::EDITOR)['documents'];
        $admin = $this->get('/api/admin/stats', Persona::ADMIN)['documents'];

        self::assertSame(2, $this->mimeTypeCount($editor, $mimeType));
        self::assertSame(4, $this->mimeTypeCount($admin, $mimeType));
        self::assertSame(array_sum(array_column($editor['byMimeType'], 'count')), $editor['total']);
        self::assertSame($editor['total'], $this->get('/api/admin/documents', Persona::EDITOR)['hydra:totalItems']);
        self::assertSame($admin['total'], $this->get('/api/admin/documents', Persona::ADMIN)['hydra:totalItems']);
    }

    /**
     * Expected node counts of the subtree of `$ancestorId` (every node when null), deleted nodes excluded.
     *
     * @return array{total: int, byNodeType: list<array{nodeType: string, count: int}>, byStatus: list<array{status: string, count: int}>, sourcesByLocale: list<array{locale: string, count: int}>}
     */
    private function expectedNodes(?int $ancestorId): array
    {
        $ids = null === $ancestorId
            ? 'SELECT id FROM nodes'
            : 'WITH RECURSIVE subtree (id) AS (SELECT id FROM nodes WHERE id = '.$ancestorId.' UNION ALL SELECT n.id FROM nodes n INNER JOIN subtree s ON n.parent_node_id = s.id) SELECT id FROM subtree';
        $connection = $this->connection();
        $nodes = 'FROM nodes n WHERE n.status <= 40 AND n.id IN ('.$ids.')';
        $labels = array_flip(NodeStatus::allLabelsAndValues());

        return [
            'total' => (int) $connection->fetchOne('SELECT COUNT(*) '.$nodes),
            'byNodeType' => array_map(
                fn (array $row) => ['nodeType' => (string) $row['nodeType'], 'count' => (int) $row['total']],
                $connection->fetchAllAssociative('SELECT n.nodetype_name AS nodeType, COUNT(*) AS total '.$nodes.' GROUP BY n.nodetype_name ORDER BY n.nodetype_name'),
            ),
            'byStatus' => array_map(
                fn (array $row) => ['status' => $labels[(int) $row['status']], 'count' => (int) $row['total']],
                $connection->fetchAllAssociative('SELECT n.status AS status, COUNT(*) AS total '.$nodes.' GROUP BY n.status ORDER BY n.status'),
            ),
            'sourcesByLocale' => array_map(
                fn (array $row) => ['locale' => (string) $row['locale'], 'count' => (int) $row['total']],
                $connection->fetchAllAssociative(
                    'SELECT t.locale AS locale, COUNT(*) AS total FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id
                    WHERE ns.node_id IN (SELECT n.id '.$nodes.') GROUP BY t.locale ORDER BY t.locale',
                ),
            ),
        ];
    }

    /**
     * @param array{byMimeType: list<array{mimeType: string, count: int}>} $documents
     */
    private function mimeTypeCount(array $documents, string $mimeType): int
    {
        foreach ($documents['byMimeType'] as $row) {
            if ($mimeType === $row['mimeType']) {
                return $row['count'];
            }
        }

        return 0;
    }

    private function createDocument(string $mimeType, bool $private = false, bool $raw = false, ?Document $original = null): Document
    {
        $em = $this->em();
        $document = (new Document())
            ->setFilename($this->token.'_'.\count($this->created['documents']).'.bin')
            ->setMimeType($mimeType)
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw)
            ->setOriginal(null !== $original ? $em->getReference(Document::class, $original->getId()) : null);
        $em->persist($document);
        $em->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    /**
     * Attaches the document to the answer of a new custom form.
     */
    private function attachToAnswer(Document $document): Document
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
        $attribute->getDocuments()->add($em->getReference(Document::class, $document->getId()));
        $em->persist($attribute);
        $em->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $document;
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

    private function chrootId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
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
