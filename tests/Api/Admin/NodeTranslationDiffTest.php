<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes/{id}/translation_diff?from=&to=`: the state of each viewable node-type
 * field between two node-sources of a node.
 */
final class NodeTranslationDiffTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private ?int $frenchSourceId = null;
    private ?string $englishOverTitle = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->frenchSourceId) {
            $this->connection()->executeStatement('DELETE FROM nodes_sources WHERE id = ?', [$this->frenchSourceId]);
            $this->connection()->executeStatement('UPDATE nodes_sources SET over_title = ? WHERE id = ?', [$this->englishOverTitle, $this->englishSourceId()]);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        $uri = $this->uri($this->nodeId('page-level-3'), 'from=en&to=fr');
        self::createClient()->request('GET', $uri);
        self::assertProblemJson(401);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
        self::assertProblemJson(401);
    }

    /**
     * Fields filled in both translations are `different` or `identical` (likely untranslated),
     * node-level relations (nodes, custom forms) are not compared.
     */
    public function testDiff(): void
    {
        $this->translate();
        $nodeId = $this->nodeId('page-level-3');
        $diff = $this->get($this->uri($nodeId, 'from=en&to=fr'), Persona::EDITOR_CHROOTED);

        self::assertSame(['@context', '@id', '@type', 'id', 'from', 'to', 'fields'], array_keys($diff));
        self::assertSame($nodeId, $diff['id']);
        self::assertSame(['locale' => 'en', 'nodeSource' => $this->englishSourceId(), 'title' => 'Page level 3', 'updatedAt' => $this->lastVersionDate($this->englishSourceId())], $diff['from']);
        self::assertSame(['locale' => 'fr', 'nodeSource' => $this->frenchSourceId, 'title' => 'Page niveau 3', 'updatedAt' => $this->lastVersionDate((int) $this->frenchSourceId)], $diff['to']);
        self::assertNotNull($diff['to']['updatedAt']);

        $fields = array_column($diff['fields'], null, 'name');
        self::assertSame(['name' => 'sub_title', 'type' => 'string', 'translatable' => true, 'state' => 'different'], $fields['sub_title']);
        self::assertSame('identical', $fields['content']['state']);
        self::assertSame('emptyTo', $fields['over_title']['state']);
        self::assertSame('emptyFrom', $fields['email_test']['state']);
        self::assertSame(['name' => 'amount', 'type' => 'decimal', 'translatable' => false, 'state' => 'empty'], $fields['amount']);
        self::assertSame('empty', $fields['images']['state']);
        foreach (['node_references', 'custom_form', 'children'] as $name) {
            self::assertArrayNotHasKey($name, $fields);
        }
        // Node-type order.
        self::assertSame(['sub_title', 'content'], \array_slice(array_keys($fields), 0, 2));

        $reverse = array_column($this->get($this->uri($nodeId, 'from=fr&to=en'), Persona::EDITOR)['fields'], 'state', 'name');
        self::assertSame('emptyFrom', $reverse['over_title']);
        self::assertSame('emptyTo', $reverse['email_test']);
    }

    /**
     * READ refused (chroot, roles) or unknown node: 404, the node is not revealed.
     */
    public function testNodeAccessIsRequired(): void
    {
        $this->translate();
        foreach ([
            [$this->nodeId('page-level-1'), Persona::EDITOR_CHROOTED],
            [$this->nodeId('page-level-3'), Persona::BACKEND_MINIMAL],
            [\PHP_INT_MAX, Persona::EDITOR],
        ] as [$nodeId, $persona]) {
            self::createClient()->request('GET', $this->uri($nodeId, 'from=en&to=fr'), ['auth_bearer' => self::personaApiToken($persona)['secret']]);
            self::assertProblemJson(404);
        }
    }

    /**
     * Missing, repeated, unknown or equal locales: 400; a node without node-source in a locale: 404.
     */
    public function testInvalidLocales(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $nodeId = $this->nodeId('page-level-3');
        foreach (['', 'from=en', 'to=fr', 'from=en&to=', 'from=xx&to=en', 'from=en&to=xx', 'from[]=en&to=fr', 'from=en&to=en'] as $query) {
            self::createClient()->request('GET', $this->uri($nodeId, $query), ['auth_bearer' => $secret]);
            self::assertProblemJson(400);
        }

        self::createClient()->request('GET', $this->uri($nodeId, 'from=en&to=fr'), ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenReads(): void
    {
        $this->translate();
        self::createClient()->request('GET', $this->uri($this->nodeId('page-level-3'), 'from=en&to=fr'), [
            'auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY),
        ]);
        self::assertResponseIsSuccessful();
    }

    /**
     * French node-source of page-level-3: another sub-title, the same content, no over-title (set
     * in English) and a test email (empty in English).
     */
    private function translate(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $node = $em->find(Node::class, $this->nodeId('page-level-3'));
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $english = $this->connection()->fetchAssociative('SELECT content, over_title, email_test FROM nodes_sources WHERE id = ?', [$this->englishSourceId()]);
        self::assertIsArray($english);
        self::assertNotEmpty($english['content']);
        self::assertNull($english['email_test']);
        $this->englishOverTitle = $english['over_title'];

        $source = (new NSPage($node, $french))->setSubTitle('Sous-titre')->setContent($english['content'])->setEmailTest('test@example.test');
        $source->setTitle('Page niveau 3');
        $em->persist($source);
        $em->flush();
        $this->frenchSourceId = (int) $source->getId();
        $this->connection()->executeStatement('UPDATE nodes_sources SET over_title = ? WHERE id = ?', ['Over title', $this->englishSourceId()]);
    }

    private function lastVersionDate(int $sourceId): ?string
    {
        $date = $this->connection()->fetchOne(
            'SELECT logged_at FROM user_log_entries WHERE object_id = ? AND object_class = ? ORDER BY version DESC LIMIT 1',
            [(string) $sourceId, NSPage::class],
        );

        return false !== $date && null !== $date ? (new \DateTimeImmutable((string) $date))->format(\DateTimeInterface::ATOM) : null;
    }

    private function uri(int $nodeId, string $query): string
    {
        return '/api/admin/nodes/'.$nodeId.'/translation_diff'.('' !== $query ? '?'.$query : '');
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

    private function englishSourceId(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT ns.id FROM nodes_sources ns INNER JOIN nodes n ON n.id = ns.node_id INNER JOIN translations t ON t.id = ns.translation_id WHERE n.node_name = 'page-level-3' AND t.locale = 'en'",
        );
    }

    private function nodeId(string $nodeName): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [$nodeName]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
