<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Versions of nodes, document translations and tag translations (subject readable, else 404,
 * then ROLE_ACCESS_VERSIONS, else 403; raw Gedmo values in `data`), and logs of documents, folders
 * and tags (role of their collection, else 403, subject readable, else 404, then
 * ROLE_ACCESS_LOGS, else 403). Node-source versions and node logs: NodeHistoryTest.
 */
final class EntityHistoryTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['nodes' => [], 'documents' => [], 'folders' => [], 'tags' => [], 'log' => []];
    /** @var array<class-string, list<int>> version subjects to clean up */
    private array $versioned = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apihist'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        foreach ($this->versioned as $class => $ids) {
            $connection->executeStatement(
                'DELETE FROM user_log_entries WHERE object_class = :class AND object_id IN (:ids)',
                ['class' => $class, 'ids' => array_map(strval(...), $ids)],
                ['ids' => ArrayParameterType::STRING],
            );
        }
        $em = $this->em();
        foreach ($this->created['nodes'] as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        foreach (['log', 'documents', 'folders', 'tags'] as $table) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$this->created[$table]]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    public function testNodeVersions(): void
    {
        $node = $this->createNode();
        $node->setVisible(false);
        $this->em()->flush();
        $uri = '/api/admin/nodes/'.$node->getId().'/versions';

        $versions = $this->get($uri, Persona::ADMIN);
        self::assertSame(2, $versions['hydra:totalItems']);
        self::assertSame([$uri.'/2', $uri.'/1'], array_column($versions['hydra:member'], '@id'));
        self::assertSame(['update', 'create'], array_column($versions['hydra:member'], 'action'));

        // Raw Gedmo values, replayed up to the version.
        $first = $this->get($uri.'/1', Persona::ADMIN)['data'];
        self::assertTrue($first['visible']);
        self::assertSame('position', $first['childrenOrder']);
        self::assertFalse($this->get($uri.'/2', Persona::ADMIN)['data']['visible']);

        $this->assertVersionsAccess($uri);
    }

    public function testDocumentTranslationVersions(): void
    {
        $document = (new Document())->setFilename($this->token.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $translation = (new DocumentTranslation())->setName('Name v1')->setDocument($document)->setTranslation($this->defaultTranslation());
        $this->persist($document, $translation);
        $translation->setName('Name v2');
        $this->em()->flush();
        $this->created['documents'][] = (int) $document->getId();
        $this->versioned[DocumentTranslation::class] = [(int) $translation->getId()];

        // The document item exposes its translation ids.
        self::assertSame([$translation->getId()], array_column($this->get('/api/admin/documents/'.$document->getId(), Persona::EDITOR)['translations'], 'id'));
        $uri = '/api/admin/document_translations/'.$translation->getId().'/versions';
        self::assertSame(2, $this->get($uri, Persona::ADMIN)['hydra:totalItems']);
        $first = $this->get($uri.'/1', Persona::ADMIN);
        self::assertEquals(['name' => 'Name v1', 'description' => null, 'externalUrl' => null, 'copyright' => null], $first['data']);
        self::assertSame('Name v2', $this->get($uri.'/2', Persona::ADMIN)['data']['name']);

        $this->assertVersionsAccess($uri);
    }

    public function testTagTranslationVersions(): void
    {
        $tag = $this->createTag();
        $translation = (new TagTranslation($tag, $this->defaultTranslation()))->setName('Tag v1');
        $this->persist($translation);
        $translation->setDescription('Described');
        $this->em()->flush();
        $this->versioned[TagTranslation::class] = [(int) $translation->getId()];

        self::assertSame([$translation->getId()], array_column($this->get('/api/admin/tags/'.$tag->getId(), Persona::EDITOR)['translations'], 'id'));
        $uri = '/api/admin/tag_translations/'.$translation->getId().'/versions';
        self::assertEquals(['name' => 'Tag v1', 'description' => 'Described'], $this->get($uri.'/2', Persona::ADMIN)['data']);

        $this->assertVersionsAccess($uri);
    }

    /**
     * Raw Gedmo values hold dates, enums and associations (`['id' => …]`): serialized as scalars.
     */
    public function testRawVersionDataIsSerialized(): void
    {
        $normalizer = static::getContainer()->get('serializer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);

        self::assertSame(
            ['publishedAt' => '2026-01-02T10:00:00+00:00', 'status' => 30, 'parent' => ['id' => 3], 'title' => null],
            $normalizer->normalize(['publishedAt' => new \DateTime('2026-01-02T10:00:00+00:00'), 'status' => NodeStatus::PUBLISHED, 'parent' => ['id' => 3], 'title' => null], 'jsonld'),
        );
    }

    public function testLogs(): void
    {
        $document = (new Document())->setFilename($this->token.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $folder = (new Folder())->setFolderName($this->token);
        $this->persist($document, $folder);
        $this->created['documents'][] = (int) $document->getId();
        $this->created['folders'][] = (int) $folder->getId();
        $tag = $this->createTag();

        foreach (['documents' => $document, 'folders' => $folder, 'tags' => $tag] as $resource => $entity) {
            $uri = '/api/admin/'.$resource.'/'.$entity->getId().'/logs';
            $this->insertLog($entity::class, (int) $entity->getId(), $resource.' updated');
            $logs = $this->get($uri, Persona::ADMIN)['hydra:member'];
            self::assertSame([$resource.' updated'], array_column($logs, 'message'));
            self::assertSame([$entity::class, (string) $entity->getId()], [$logs[0]['entityClass'], $logs[0]['entityId']]);

            $this->request($uri, Persona::EDITOR);
            self::assertProblemJson(403);
            $this->request('/api/admin/'.$resource.'/'.\PHP_INT_MAX.'/logs', Persona::ADMIN);
            self::assertProblemJson(404);
        }
    }

    /**
     * 403 without ROLE_ACCESS_VERSIONS on a readable subject, 404 on an unreadable one.
     */
    private function assertVersionsAccess(string $uri): void
    {
        foreach ([$uri, $uri.'/1'] as $operation) {
            $this->request($operation, Persona::EDITOR);
            self::assertProblemJson(403);
            $this->request($operation, Persona::BACKEND_MINIMAL);
            self::assertProblemJson(404);
        }
        $this->request($uri.'/99', Persona::ADMIN);
        self::assertProblemJson(404);
    }

    private function createNode(): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $this->defaultTranslation(), flush: true);
        $this->created['nodes'][] = (int) $source->getNode()->getId();
        $this->versioned[Node::class] = [(int) $source->getNode()->getId()];
        $this->versioned[NSPage::class] = [(int) $source->getId()];

        return $source->getNode();
    }

    private function createTag(): Tag
    {
        $tag = (new Tag())->setTagName($this->token);
        $this->persist($tag);
        $this->created['tags'][] = (int) $tag->getId();

        return $tag;
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
    }

    private function insertLog(string $entityClass, int $entityId, string $message): void
    {
        $this->connection()->insert('log', [
            'datetime' => '2026-01-01 10:00:00',
            'entity_class' => $entityClass,
            'entity_id' => (string) $entityId,
            'level' => 200,
            'message' => $message,
        ]);
        $this->created['log'][] = (int) $this->connection()->lastInsertId();
    }

    private function request(string $uri, Persona $persona): void
    {
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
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
