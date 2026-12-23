<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSArticle;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\IdResettingUser;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET`, `PATCH` and `DELETE /api/admin/nodes/{id}/sources/{locale}` (NodesSourcesUpdater): the node is read as the
 * node item (404 outside the chroot), then EDIT_CONTENT (DELETE) is voted, then each change.
 * The writes check `If-Match` against the ETag of this item (AdminEtag), relations included.
 */
final class NodeSourceWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $nodes = [];
    /** @var list<int> */
    private array $documents = [];
    /** @var list<int> */
    private array $users = [];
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
        foreach ($this->users as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }
        foreach (array_reverse($this->nodes) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        $types = ['ids' => ArrayParameterType::INTEGER];
        $this->connection()->executeStatement('DELETE FROM nodes_sources_documents WHERE document_id IN (:ids)', ['ids' => [0, ...$this->documents]], $types);
        $this->connection()->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], $types);
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testItemShape(): void
    {
        $node = $this->createNode('Article');
        $alias = new UrlAlias();
        $alias->setAlias('api-source-alias-'.uniqid());
        $alias->setNodeSource($this->source($node, 'en'));
        $this->em()->persist($alias);
        $this->em()->flush();

        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$node.'/sources/en', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $source = $response->toArray();
        self::assertSame([
            '@context', '@id', '@type', 'id', 'node', 'locale', 'title', 'publishedAt', 'unpublishedAt', 'metaTitle',
            'metaDescription', 'noIndex', 'fields', 'urlAliases', 'addressEffects',
        ], array_keys($source));
        self::assertSame(['/api/admin/nodes/'.$node.'/sources/en', $node, 'en'], [$source['@id'], $source['node'], $source['locale']]);
        self::assertSame([['id' => (int) $alias->getId(), 'alias' => $alias->getAlias()]], $source['urlAliases']);
        self::assertSame([], $source['fields']['images']);

        // The node item embeds it, with its IRI, without its URL aliases.
        $embedded = $this->get('/api/admin/nodes/'.$node, Persona::EDITOR)['sources'][0];
        self::assertSame(['/api/admin/nodes/'.$node.'/sources/en', null], [$embedded['@id'], $embedded['urlAliases']]);

        $this->get('/api/admin/nodes/'.$node.'/sources/fr', Persona::EDITOR);
        self::assertProblemJson(404);
    }

    public function testEditorPatchesAndChrootedEditorIsLimitedToItsChroot(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';

        $source = $this->patch($uri, Persona::EDITOR, ['title' => 'API title', 'metaTitle' => 'API meta', 'id' => 0, 'fields' => ['content' => 'API content']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['API title', 'API meta', 'API content'], [$source['title'], $source['metaTitle'], $source['fields']['content']]);
        self::assertSame('API content', $this->get($uri, Persona::EDITOR)['fields']['content']);

        // A chrooted editor (chroot resolved per user, created before its children).
        $chroot = $this->createNode('Article');
        $inside = $this->createNode('Article', $chroot);
        $secret = $this->createUser(['ROLE_ACCESS_NODES'], $chroot);
        $this->patch($uri, $secret, ['title' => 'Outside']);
        self::assertProblemJson(404);
        $this->get($uri, $secret);
        self::assertProblemJson(404);
        $this->patch('/api/admin/nodes/'.$inside.'/sources/en', $secret, ['fields' => ['content' => 'Inside']]);
        self::assertResponseStatusCodeSame(200);

        $this->patch($uri, Persona::EDITOR, ['fields' => ['unknown_field' => 'x']]);
        self::assertSame(['unknown_field'], array_column($this->lastProblem(422), 'propertyPath'));
        $this->patch($uri, Persona::EDITOR, ['fields' => ['content', 'x']]);
        self::assertProblemJson(400);
        $this->patch($uri, Persona::EDITOR, ['title' => 'Top', 'fields' => ['title' => 'Nested']]);
        self::assertProblemJson(400);
    }

    public function testNodeSourceLogs(): void
    {
        $node = $this->createNode('Article');
        $this->translate($node, 'fr');
        [$en, $fr] = [(int) $this->source($node, 'en')->getId(), (int) $this->source($node, 'fr')->getId()];
        // Node-source logs are stored under NodesSources, whatever the node-type class.
        $log = $this->insertLog($en);
        $this->insertLog($fr);

        self::assertSame([$log], array_column($this->get('/api/admin/node_sources/'.$en.'/logs', Persona::EDITOR)['hydra:member'], 'id'));
        $this->get('/api/admin/node_sources/'.$en.'/logs', $this->createUser(['ROLE_ACCESS_NODES'], $this->createNode('Article')));
        self::assertProblemJson(404);
    }

    public function testFieldsTheUserMayNotViewAreRefused(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        // NodeTypeFieldVoter::VIEW: documents fields need ROLE_ACCESS_DOCUMENTS.
        $secret = $this->createUser(['ROLE_ACCESS_NODES']);

        self::assertArrayNotHasKey('images', $this->get($uri, $secret)['fields']);
        $this->patch($uri, $secret, ['fields' => ['images' => []]]);
        self::assertProblemJson(403);
        $this->patch($uri, $secret, ['fields' => ['content' => 'Allowed']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testUniversalFieldOutsideDefaultTranslationIsAViolation(): void
    {
        $node = $this->createNode('Article');
        $this->translate($node, 'fr');
        $document = $this->createDocument();

        $this->patch('/api/admin/nodes/'.$node.'/sources/fr', Persona::EDITOR, ['fields' => ['images' => [$document]]]);
        self::assertSame(['images'], array_column($this->lastProblem(422), 'propertyPath'));
        $this->patch('/api/admin/nodes/'.$node.'/sources/fr', Persona::EDITOR, ['fields' => ['content' => 'Contenu']]);
        self::assertResponseStatusCodeSame(200);
        $this->patch('/api/admin/nodes/'.$node.'/sources/en', Persona::EDITOR, ['fields' => ['images' => [$document]]]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testRequiredFieldsAreViolations(): void
    {
        $node = $this->createNode('Page');

        $this->patch('/api/admin/nodes/'.$node.'/sources/en', Persona::EDITOR, ['fields' => ['sub_title' => '']]);
        self::assertContains('sub_title', array_column($this->lastProblem(422), 'propertyPath'));
    }

    public function testDocumentsKeepHotspotAndOrder(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        [$first, $second] = [$this->createDocument(), $this->createDocument()];

        $images = $this->patch($uri, Persona::EDITOR, ['fields' => ['images' => [
            ['document' => $second, 'hotspot' => ['x' => 0.25, 'y' => 0.75], 'imageCropAlignment' => 'top'],
            $first,
        ]]])['fields']['images'] ?? null;
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$second, $first], array_column($images ?? [], 'id'));
        self::assertSame([['x' => 0.25, 'y' => 0.75], 'top'], [$images[0]['hotspot'], $images[0]['imageCropAlignment']]);

        $this->patch($uri, Persona::EDITOR, ['fields' => ['images' => [$first, $second]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$first, $second], array_column($this->get($uri, Persona::EDITOR)['fields']['images'], 'id'));

        $this->patch($uri, Persona::EDITOR, ['fields' => ['images' => [['document' => $first, 'hotspot' => ['x' => 2, 'y' => 0]]]]]);
        self::assertSame(['images[0].hotspot'], array_column($this->lastProblem(422), 'propertyPath'));
    }

    /**
     * A many-to-one reference is kept when unchanged or not sent, changed and cleared; a dry run writes nothing.
     */
    public function testManyToOneReferenceIsKeptChangedAndCleared(): void
    {
        $ids = [];
        foreach (range(0, 1) as $index) {
            $this->createUser([]);
            $ids[$index] = $this->users[$index];
        }
        $node = $this->createNode('Page');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        $path = sprintf('nodes/%s/sources/en/main_user', $node);
        $source = $this->source($node, 'en');
        \assert($source instanceof NSPage);
        $source->setMainUser($this->em()->find(User::class, $ids[0]));
        $this->em()->flush();

        foreach ([
            [['title' => 'Reference kept'], $ids[0], false],
            [['fields' => ['main_user' => $ids[0]]], $ids[0], false],
            [['fields' => ['main_user' => $ids[1]]], $ids[1], true],
            [['fields' => ['main_user' => null]], null, true],
        ] as [$body, $expected, $changed]) {
            $before = $this->mainUserId($node);
            $result = $this->patchPage($uri.'?dryRun=1', $body);
            self::assertResponseStatusCodeSame(200);
            self::assertSame($changed, \array_key_exists($path, $result['changes']));
            self::assertSame($before, $this->mainUserId($node));

            $this->patchPage($uri, $body);
            self::assertResponseStatusCodeSame(200);
            self::assertSame($expected, $this->mainUserId($node));
        }
    }

    public function testAddedReferenceOutsideFieldTypesIsRefusedAndExistingOnesKept(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        // `related_article` accepts Article nodes; a Page referenced before the rule stays valid.
        $page = $this->createNode('Page');
        $article = $this->createNode('Article');
        $field = static::getContainer()->get(NodeTypes::class)->get('Article')?->getFieldByName('related_article');
        self::assertNotNull($field);
        $em = $this->em();
        $em->persist(new NodesToNodes($em->find(Node::class, $node) ?? throw new \LogicException(), $em->find(Node::class, $page) ?? throw new \LogicException(), $field));
        $em->flush();

        $this->patch($uri, Persona::EDITOR, ['fields' => ['related_article' => [$page, $article]]]);
        self::assertResponseStatusCodeSame(200);
        $this->patch($uri, Persona::EDITOR, ['fields' => ['related_article' => [$page, $article, $this->createNode('Page')]]]);
        self::assertSame(['related_article'], array_column($this->lastProblem(422), 'propertyPath'));
        self::assertSame([$page, $article], array_column($this->get($uri, Persona::EDITOR)['fields']['related_article'], 'id'));
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        $title = $this->source($node, 'en')->getTitle();

        $this->patch($uri, Persona::EDITOR, ['title' => 'Read-only'], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->patch($uri.'?dryRun=1', Persona::EDITOR, ['title' => 'Read-only'], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['nodes/'.$node.'/sources/en/title' => ['from' => $title, 'to' => 'Read-only']], []], [$result['changes'], $result['warnings']]);
        self::assertSame($title, $this->get($uri, Persona::EDITOR)['title']);
    }

    public function testIfMatchUsesTheETagOfTheTranslation(): void
    {
        $node = $this->createNode('Article');
        $this->translate($node, 'fr');
        $en = '/api/admin/nodes/'.$node.'/sources/en';
        $fr = '/api/admin/nodes/'.$node.'/sources/fr';
        $etag = $this->etag($en);

        $this->patch($en.'?dryRun=1', Persona::EDITOR, ['title' => 'Stale'], headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        $this->patch($en, Persona::EDITOR, ['title' => 'Stale'], headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        $this->delete($fr, Persona::DELETER, headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);

        $this->patch($en, Persona::EDITOR, ['title' => 'Fresh'], headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $updated = self::getClient()?->getResponse()?->headers->get('etag');
        self::assertNotSame($etag, $updated);
        self::assertSame($updated, $this->etag($en));

        // Another translation has its own ETag.
        $this->patch($fr, Persona::EDITOR, ['fields' => ['content' => 'Contenu']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($updated, $this->etag($en));

        // Relations only: reordering documents changes it.
        [$first, $second] = [$this->createDocument(), $this->createDocument()];
        $this->patch($en, Persona::EDITOR, ['fields' => ['images' => [$first, $second]]]);
        $before = $this->etag($en);
        $this->patch($en, Persona::EDITOR, ['fields' => ['images' => [$second, $first]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($before, $this->etag($en));
    }

    public function testDeleteATranslationButNeverTheLast(): void
    {
        $node = $this->createNode('Article');
        $this->translate($node, 'fr');
        $fr = '/api/admin/nodes/'.$node.'/sources/fr';

        $this->delete($fr, Persona::EDITOR);
        self::assertProblemJson(403);
        $this->delete($fr, Persona::DELETER, readOnly: true);
        self::assertProblemJson(403);
        $result = $this->delete($fr.'?dryRun=1', Persona::DELETER, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nodes/'.$node.'/sources/fr'], array_keys($result['changes']));

        $this->delete($fr, Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        $this->get($fr, Persona::DELETER);
        self::assertProblemJson(404);
        $this->delete('/api/admin/nodes/'.$node.'/sources/en', Persona::DELETER);
        self::assertProblemJson(422);
        $this->get('/api/admin/nodes/'.$node.'/sources/en', Persona::DELETER);
        self::assertResponseIsSuccessful();
    }

    /**
     * Page fields are required in the dev app. A dry run reads a reference which loses its id when cloned.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patchPage(string $uri, array $body): array
    {
        $this->em()->clear();
        $secret = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        $client = self::createClient();
        foreach (static::getContainer()->get(DecoratedNodeTypes::class)->get('Page')?->getFields() ?? [] as $field) {
            $field->setRequired(false);
        }
        if (str_contains($uri, 'dryRun')) {
            IdResettingUser::listenTo($this->em());
        }

        return $client->request('PATCH', $uri, [
            'auth_bearer' => $secret,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json'],
            'body' => json_encode($body, \JSON_THROW_ON_ERROR),
        ])->toArray();
    }

    private function mainUserId(int $node): ?int
    {
        $id = $this->connection()->fetchOne('SELECT main_user_id FROM nodes_sources WHERE node_id = ?', [$node]);

        return null !== $id ? (int) $id : null;
    }

    /**
     * @return list<array<string, mixed>> violations of the last response, asserted as a problem+json
     */
    private function lastProblem(int $status): array
    {
        return self::assertProblemJson($status)['violations'] ?? [];
    }

    /**
     * @param Persona|string $persona a persona, or a personal token secret
     *
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona|string $persona): array
    {
        $this->em()->clear();

        return self::createClient()->request('GET', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json'],
        ])->toArray(false);
    }

    private function etag(string $uri): string
    {
        $this->em()->clear();
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    /**
     * @param Persona|string        $persona a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function patch(string $uri, Persona|string $persona, array $body, bool $readOnly = false, array $headers = []): array
    {
        $this->em()->clear();

        return self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json', ...$headers],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ])->toArray(false);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed> empty for a 204
     */
    private function delete(string $uri, Persona $persona, bool $readOnly = false, array $headers = []): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('DELETE', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json', ...$headers],
        ]);

        return 204 === $response->getStatusCode() ? [] : $response->toArray(false);
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?int $chroot = null): string
    {
        $user = new User();
        $user->setUsername('node-source-writes-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $this->em()->find(Node::class, $chroot) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'node-source writes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function createNode(string $nodeType, ?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $this->translation('en'),
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->nodes[] = $id;

        return $id;
    }

    private function translate(int $node, string $locale): void
    {
        $em = $this->em();
        $source = new NSArticle($em->find(Node::class, $node) ?? throw new \LogicException(), $this->translation($locale));
        $source->setTitle('API source '.$locale);
        $em->persist($source);
        $em->flush();
    }

    private function insertLog(int $sourceId): int
    {
        $this->connection()->insert('log', [
            'datetime' => '2026-01-01 10:00:00',
            'channel' => 'roadiz',
            'entity_class' => NodesSources::class,
            'entity_id' => (string) $sourceId,
            'level' => 200,
            'message' => 'Node-source log',
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    private function createDocument(): int
    {
        $document = (new Document())
            ->setFilename('node-source-writes-'.uniqid().'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('apitest');
        $this->em()->persist($document);
        $this->em()->flush();
        $id = (int) $document->getId();
        $this->documents[] = $id;

        return $id;
    }

    private function source(int $node, string $locale): NodesSources
    {
        $source = $this->em()->find(Node::class, $node)?->getNodeSources()->findFirst(
            fn (int $key, NodesSources $source) => $source->getTranslation()->getLocale() === $locale,
        );
        self::assertInstanceOf(NodesSources::class, $source);

        return $source;
    }

    private function translation(string $locale): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
