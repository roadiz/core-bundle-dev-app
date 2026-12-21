<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\EffectsCollectorTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/batch` (AdminBatchProcessor): admin writes run in order in one transaction, each one handled as
 * if sent alone; the first failure rolls them all back, deferred effects included.
 */
final class BatchTest extends ApiTestCase
{
    use EffectsCollectorTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
    /** @var list<int> */
    private array $tags = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        foreach ($this->tags as $id) {
            $tag = $em->find(Tag::class, $id);
            if (null !== $tag) {
                $em->remove($tag);
                $em->flush();
            }
        }
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    /**
     * A page with a block and tags (A14): later operations refer to the page created by the first one, in a path or,
     * with its JSON type, in a body.
     */
    public function testCreatesPageWithBlockAndTags(): void
    {
        $parent = $this->createNode();
        $tag = $this->createTag();

        $result = $this->batch([
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page', 'title' => 'Batch page']],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{0.id}}/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'PUT', 'path' => '/api/admin/nodes/{{0.id}}/tags', 'body' => ['tags' => [$tag]]],
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page', 'placement' => ['position' => 'before', 'sibling' => '{{0.id}}']]],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([201, 201, 200, 201], array_column($result['results'], 'status'));
        [$page, $block, $tagged, $sibling] = $result['results'];
        $pageId = $page['body']['id'];
        self::assertSame('Batch page', $page['body']['sources'][0]['title'] ?? null);
        self::assertSame($pageId, $block['body']['parent']);
        self::assertSame([$tag], array_column($tagged['body']['tags'], 'id'));
        self::assertArrayHasKey('location', $page);
        self::assertSame([$sibling['body']['id'], $pageId], $this->children($parent));
        self::assertSame([$block['body']['id']], $this->children($pageId));
        self::assertSame([$tag], $this->tagIds($pageId));
        // Effects deferred by the operations leave once the batch is committed.
        self::assertNotEmpty(array_filter(self::sentMessages(), fn (object $message) => $message instanceof SolrReindexMessage));
    }

    /**
     * A chrooted editor refers to a node created earlier in the batch: the offspring of its chroot, purged after the
     * commit only, are read from the database while the batch has uncommitted writes.
     */
    public function testChrootedEditorRefersToCreatedNode(): void
    {
        $chroot = (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);

        $result = $this->batch([
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$chroot.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{0.id}}/children', 'body' => ['nodeType' => 'BasicBlock']],
            // Unchanged settings need no settings right, only EDIT_CONTENT, voted inside the chroot.
            ['method' => 'PATCH', 'path' => '/api/admin/nodes/{{1.id}}', 'body' => ['visible' => true, 'hideChildren' => false]],
        ], Persona::EDITOR_CHROOTED);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([201, 201, 200], array_column($result['results'], 'status'));
        self::assertSame($result['results'][1]['body']['id'], $result['results'][2]['body']['id'] ?? null);
        self::assertSame([$result['results'][1]['body']['id']], $this->children($result['results'][0]['body']['id']));
    }

    /**
     * The third operation is refused (an editor may not publish): the node created and tagged by the first two is
     * rolled back, and the effects they deferred are dropped.
     */
    public function testFailedOperationRollsBackEverything(): void
    {
        $parent = $this->createNode();
        $tag = $this->createTag();

        $this->batch([
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'PUT', 'path' => '/api/admin/nodes/{{0.id}}/tags', 'body' => ['tags' => [$tag]]],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{0.id}}/publish'],
        ]);

        $problem = self::assertProblemJson(403);
        self::assertSame(2, $problem['operationIndex'] ?? null);
        self::assertSame(403, $problem['problem']['status'] ?? null);
        self::assertSame([], $this->children($parent));
        self::assertSame([], array_filter(self::sentMessages(), fn (object $message) => $message instanceof SolrReindexMessage));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nodes_tags WHERE tag_id = ?', [$tag]));

        // A reference to a missing property is refused the same way.
        $this->batch([
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'PUT', 'path' => '/api/admin/nodes/{{0.unknown}}/tags', 'body' => ['tags' => [$tag]]],
        ]);
        self::assertSame(1, self::assertProblemJson(422)['operationIndex'] ?? null);
        self::assertSame([], $this->children($parent));
    }

    /**
     * A token without administration is refused the administration operation of a batch (EDIT_WEBHOOK, voted on
     * ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS): the node created before it is rolled back. A full token of the same user runs
     * the whole batch.
     */
    public function testTokenWithoutAdministrationRollsBackOnAdministrationOperation(): void
    {
        $parent = $this->createNode();
        $customForm = (new CustomForm())->setName('batch-'.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $operations = [
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'PATCH', 'path' => '/api/admin/custom_forms/'.$customForm->getId().'/webhook', 'body' => ['enabled' => false]],
        ];

        try {
            $this->batch($operations, Persona::SUPERADMIN, administration: false);
            $problem = self::assertProblemJson(403);
            self::assertSame(1, $problem['operationIndex'] ?? null);
            self::assertSame([], $this->children($parent));

            $result = $this->batch($operations, Persona::SUPERADMIN);
            self::assertResponseStatusCodeSame(200);
            self::assertSame([201, 200], array_column($result['results'], 'status'));
            self::assertCount(1, $this->children($parent));
        } finally {
            $this->connection()->executeStatement('DELETE FROM custom_forms WHERE id = ?', [$customForm->getId()]);
        }
    }

    /**
     * `If-Match` per operation: a stale ETag refuses the batch (412, everything rolled back); a valid one passes, and
     * the operation result carries the ETag of the next GET.
     */
    public function testIfMatchInsideABatch(): void
    {
        $parent = $this->createNode();
        $uri = '/api/admin/nodes/'.$parent;
        $etag = $this->etag($uri);

        $this->batch([
            ['method' => 'POST', 'path' => $uri.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'PATCH', 'path' => $uri, 'body' => ['ttl' => 5], 'headers' => ['If-Match' => '"stale"']],
        ], Persona::ADMIN);
        $problem = self::assertProblemJson(412);
        self::assertSame(1, $problem['operationIndex'] ?? null);
        self::assertSame(412, $problem['problem']['status'] ?? null);
        self::assertSame([], $this->children($parent));
        self::assertSame($etag, $this->etag($uri));

        $result = $this->batch([
            ['method' => 'PATCH', 'path' => $uri, 'body' => ['ttl' => 5], 'headers' => ['If-Match' => $etag]],
        ], Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(200, $result['results'][0]['status'] ?? null);
        self::assertIsString($result['results'][0]['etag'] ?? null);
        self::assertNotSame($etag, $result['results'][0]['etag']);
        self::assertSame($this->etag($uri), $result['results'][0]['etag']);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $parent = $this->createNode();
        $operations = [['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']]];

        $this->batch($operations, readOnly: true);
        self::assertProblemJson(403);

        $result = $this->batch($operations, readOnly: true, query: '?dryRun=1');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['status' => 200, 'body' => ['changes' => [], 'warnings' => []]]], $result['results']);
        self::assertSame([], $this->children($parent));

        // A dry run creates nothing to refer to.
        $this->batch([
            ...$operations,
            ['method' => 'PUT', 'path' => '/api/admin/nodes/{{0.id}}/tags', 'body' => ['tags' => []]],
        ], query: '?dryRun=1');
        self::assertProblemJson(422);
    }

    /**
     * The path of an operation cannot escape the dry run of the batch: a fragment is refused, and its own `dryRun`
     * parameters are replaced.
     */
    public function testDryRunCannotBeEscapedByThePath(): void
    {
        $parent = $this->createNode();
        $path = '/api/admin/nodes/'.$parent.'/children';

        $this->batch([['method' => 'POST', 'path' => $path.'#', 'body' => ['nodeType' => 'Page']]], readOnly: true, query: '?dryRun=1');
        self::assertProblemJson(422);

        foreach (['?dryRun=0', '?dryRun[]=0', '?dry%52un=0', '?dryRun=0&dryRun=0'] as $query) {
            $result = $this->batch([['method' => 'POST', 'path' => $path.$query, 'body' => ['nodeType' => 'Page']]], readOnly: true, query: '?dryRun=1');
            self::assertResponseStatusCodeSame(200);
            self::assertSame([['status' => 200, 'body' => ['changes' => [], 'warnings' => []]]], $result['results'], $query);
        }
        self::assertSame([], $this->children($parent));
    }

    public function testInvalidBatchesAreRefused(): void
    {
        $parent = $this->createNode();
        $create = ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']];
        $max = self::getContainer()->getParameter('roadiz_api.admin.batch_max_operations');
        self::assertIsInt($max);

        foreach ([
            'empty' => [],
            'over limit' => array_fill(0, $max + 1, $create),
            'GET' => [['method' => 'GET', 'path' => '/api/admin/nodes/'.$parent]],
            'outside /api/admin' => [['method' => 'POST', 'path' => '/api/nodes']],
            'header' => [['method' => 'DELETE', 'path' => '/api/admin/nodes/'.$parent, 'headers' => ['Authorization' => 'Bearer x']]],
        ] as $case => $operations) {
            $this->batch($operations);
            self::assertProblemJson(422);
            self::assertSame([], $this->children($parent), $case);
        }

        // A batch cannot contain a batch.
        $this->batch([$create, ['method' => 'POST', 'path' => '/api/admin/batch', 'body' => ['operations' => []]]]);
        self::assertSame(1, self::assertProblemJson(422)['operationIndex'] ?? null);
        self::assertSame([], $this->children($parent));
    }

    /**
     * A batch of N operations counts as N writes; without enough budget left, nothing runs.
     */
    public function testConsumesOneWritePerOperation(): void
    {
        $parent = $this->createNode();
        $factory = self::getContainer()->get('limiter.'.AdminRateLimitListener::WRITE_LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create('user_'.self::persona(Persona::EDITOR)->getUserIdentifier());
        $limiter->reset();
        $create = ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']];

        try {
            $before = $limiter->consume(0)->getRemainingTokens();
            $this->batch([$create, $create, $create]);
            self::assertResponseStatusCodeSame(200);
            self::assertSame($before - 3, $limiter->consume(0)->getRemainingTokens());

            // The batch request itself is accepted, its two other operations are not.
            self::assertTrue($limiter->consume($limiter->consume(0)->getRemainingTokens() - 2)->isAccepted());
            $created = $this->children($parent);
            $this->batch([$create, $create, $create]);
            self::assertProblemJson(429);
            self::assertSame($created, $this->children($parent));
        } finally {
            $limiter->reset();
        }
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return array<string, mixed>
     */
    private function batch(array $operations, Persona $persona = Persona::EDITOR, bool $readOnly = false, string $query = '', bool $administration = true): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('POST', '/api/admin/batch'.$query, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly, $administration)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['operations' => $operations],
        ]);
        $result = $response->toArray(false);
        foreach ($result['results'] ?? [] as $operation) {
            if (201 === $operation['status']) {
                $this->created[] = (int) $operation['body']['id'];
            }
        }

        return $result;
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? throw new \LogicException('Missing ETag.');
    }

    /**
     * @return list<int>
     */
    private function children(int $parentId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ? ORDER BY position', [$parentId]));
    }

    /**
     * @return list<int>
     */
    private function tagIds(int $node): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT tag_id FROM nodes_tags WHERE node_id = ? ORDER BY position', [$node]));
    }

    private function createNode(): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($type);
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $type, translation: $translation, flush: true);
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
    }

    private function createTag(): int
    {
        $tag = (new Tag())->setTagName('batch-'.uniqid());
        $this->em()->persist($tag);
        $this->em()->flush();
        $id = (int) $tag->getId();
        $this->tags[] = $id;

        return $id;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
