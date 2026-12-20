<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use RZ\Roadiz\SolrBundle\Message\SolrFullReindexMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/solr/reindex` (RoadizSolrBundle, AdminSolrReindexProcessor): ROLE_SUPERADMIN, queues a
 * SolrFullReindexMessage; a dry run queues nothing. SolrReindexWithoutSolrBundleTest covers its absence without the
 * bundle.
 */
final class SolrReindexTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private int $maxLogId = 0;
    private ?Client $client = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        $this->client = null;

        parent::tearDown();
    }

    public function testSuperadminQueuesAFullReindex(): void
    {
        $result = $this->post('', Persona::SUPERADMIN);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(['status' => 'queued', 'dryRun' => false, 'queued' => ['solr']], $result);
        $messages = $this->queued();
        self::assertCount(1, $messages);
        self::assertSame(self::persona(Persona::SUPERADMIN)->getUserIdentifier(), $messages[0]->username);
    }

    public function testDryRunQueuesNothing(): void
    {
        $result = $this->post('?dryRun=1', Persona::SUPERADMIN, readOnly: true);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['status' => 'checked', 'dryRun' => true, 'queued' => ['solr']], $result);
        self::assertSame([], $this->queued());
    }

    public function testEditorAndReadOnlyTokensMayNotQueue(): void
    {
        $this->post('', Persona::ADMIN);
        self::assertProblemJson(403);
        $this->post('?dryRun=1', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->post('', Persona::SUPERADMIN, readOnly: true);
        self::assertProblemJson(403);
        self::assertSame([], $this->queued());
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $query, Persona $persona, bool $readOnly = false): array
    {
        self::assertNotNull($this->client);

        return $this->client->request('POST', '/api/admin/solr/reindex'.$query, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @return list<SolrFullReindexMessage>
     */
    private function queued(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SolrFullReindexMessage) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
