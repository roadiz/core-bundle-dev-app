<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/{node_sources|document_translations|tag_translations}/{id}/versions/{version}/revert`: subject
 * readable (else 404), ROLE_ACCESS_VERSIONS (else 403), the edit vote, then the Core reverter restores the version as
 * a new one and the answer lists the applied `changes` and `warnings`, as `dryRun=1`, which writes nothing.
 */
final class VersionRevertTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['nodes' => [], 'documents' => [], 'tags' => []];
    /** @var list<array{class-string, int}> version subjects to clean up */
    private array $versioned = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->prefix = 'apirev-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $connection = $em->getConnection();
        foreach ($this->versioned as [$class, $id]) {
            $connection->executeStatement('DELETE FROM user_log_entries WHERE object_class = ? AND object_id = ?', [$class, (string) $id]);
        }
        $em->clear();
        foreach ($this->created['nodes'] as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        foreach (['documents', 'tags'] as $table) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$this->created[$table]]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    public function testNodeSourceRevertCreatesAVersion(): void
    {
        $source = $this->createEditedSource();
        $uri = '/api/admin/node_sources/'.$source->getId().'/versions/2/revert';
        $versions = $this->versionCount($source);
        $prefix = \sprintf('nodes/%s/sources/%s/', $source->getNode()->getId(), $source->getTranslation()->getLocale());
        $expected = [
            'changes' => [
                $prefix.'title' => ['from' => $this->prefix.' second', 'to' => $this->prefix],
                $prefix.'content' => ['from' => 'second content', 'to' => 'first content'],
            ],
            'warnings' => [],
        ];

        $planned = $this->post($uri.'?dryRun=1', Persona::ADMIN);
        self::assertEqualsCanonicalizing($expected['changes'], $planned['changes']);
        self::assertSame([], $planned['warnings']);
        self::assertSame([$this->prefix.' second', 'second content'], $this->stored($source));
        self::assertSame($versions, $this->versionCount($source));

        self::assertEquals($planned, $this->post($uri, Persona::ADMIN));
        self::assertSame([$this->prefix, 'first content'], $this->stored($source));
        self::assertSame($versions + 1, $this->versionCount($source));
    }

    public function testRemovedFieldIsSkippedWithAWarning(): void
    {
        $source = $this->createEditedSource();
        $entries = $this->userLogEntries()->getLogEntries($source);
        $entry = $entries[\count($entries) - 2] ?? null;
        self::assertInstanceOf(UserLogEntry::class, $entry);
        $entry->setData([...$entry->getData() ?? [], 'removedField' => 'lost']);
        $this->em()->flush();

        $result = $this->post('/api/admin/node_sources/'.$source->getId().'/versions/2/revert', Persona::ADMIN);
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('removedField', $result['warnings'][0]);
        self::assertSame([$this->prefix, 'first content'], $this->stored($source));
    }

    public function testAccess(): void
    {
        $source = $this->createEditedSource();
        $uri = '/api/admin/node_sources/'.$source->getId().'/versions/2/revert';

        $this->post('/api/admin/node_sources/'.$source->getId().'/versions/99/revert', Persona::ADMIN);
        self::assertProblemJson(404);
        $this->post('/api/admin/node_sources/'.\PHP_INT_MAX.'/versions/1/revert', Persona::ADMIN);
        self::assertProblemJson(404);
        // Readable node (editor), without ROLE_ACCESS_VERSIONS.
        $this->post($uri, Persona::EDITOR);
        self::assertProblemJson(403);
        // Read-only token: refused, unless dry run.
        $this->post($uri, Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        self::assertNotSame([], $this->post($uri.'?dryRun=1', Persona::ADMIN, readOnly: true)['changes']);
        self::assertSame([$this->prefix.' second', 'second content'], $this->stored($source));
    }

    public function testDocumentTranslationRevert(): void
    {
        $document = (new Document())->setFilename($this->prefix.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $translation = (new DocumentTranslation())->setName('Name v1')->setDocument($document)->setTranslation($this->defaultTranslation());
        $this->persist($document, $translation);
        $this->created['documents'][] = (int) $document->getId();
        $this->versioned[] = [$translation::class, (int) $translation->getId()];
        $translation->setName('Name v2');
        $this->em()->flush();
        $versions = $this->versionCount($translation);

        $result = $this->post('/api/admin/document_translations/'.$translation->getId().'/versions/1/revert', Persona::ADMIN);
        $path = \sprintf('documents/%s/translations/%s/name', $document->getId(), $translation->getTranslation()->getLocale());
        self::assertSame(['from' => 'Name v2', 'to' => 'Name v1'], $result['changes'][$path] ?? null);
        $this->em()->clear();
        self::assertSame('Name v1', $this->em()->find(DocumentTranslation::class, $translation->getId())?->getName());
        self::assertSame($versions + 1, $this->versionCount($translation));
    }

    public function testTagTranslationRevert(): void
    {
        $tag = (new Tag())->setTagName($this->prefix);
        $translation = (new TagTranslation($tag, $this->defaultTranslation()))->setName('Tag v1');
        $this->persist($tag, $translation);
        $this->created['tags'][] = (int) $tag->getId();
        $this->versioned[] = [$translation::class, (int) $translation->getId()];
        $translation->setDescription('Described');
        $this->em()->flush();
        $versions = $this->versionCount($translation);

        $result = $this->post('/api/admin/tag_translations/'.$translation->getId().'/versions/1/revert', Persona::ADMIN);
        $path = \sprintf('tags/%s/translations/%s/description', $tag->getId(), $translation->getTranslation()->getLocale());
        self::assertSame(['from' => 'Described', 'to' => null], $result['changes'][$path] ?? null);
        $this->em()->clear();
        self::assertNull($this->em()->find(TagTranslation::class, $translation->getId())?->getDescription());
        self::assertSame($versions + 1, $this->versionCount($translation));
    }

    /**
     * A node-source created (version 1, title "{prefix}"), given a content (version 2), then edited: title and
     * content changed (version 3).
     */
    private function createEditedSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $source = $container->get(NodeCreator::class)->create(Actor::system(), new NodeCreationInput($nodeType, $this->defaultTranslation(), null, $this->prefix));
        $this->created['nodes'][] = (int) $source->getNode()->getId();
        $this->versioned[] = [$source::class, (int) $source->getId()];
        $this->versioned[] = [Node::class, (int) $source->getNode()->getId()];
        $updater = $container->get(NodesSourcesUpdater::class);
        $updater->update(Actor::system(), $source, new NodesSourcesInput(['content' => 'first content'], true));
        $updater->update(Actor::system(), $source, new NodesSourcesInput(['title' => $this->prefix.' second', 'content' => 'second content'], true));

        return $source;
    }

    /**
     * @return array{string|null, string|null} the stored title and content
     */
    private function stored(NodesSources $source): array
    {
        $this->em()->clear();
        $fresh = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $fresh);

        return [$fresh->getTitle(), $fresh->getContent()]; // @phpstan-ignore method.notFound
    }

    private function versionCount(object $subject): int
    {
        return \count($this->userLogEntries()->getLogEntries($subject));
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $uri, Persona $persona, bool $readOnly = false): array
    {
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ]);

        return $response->toArray(false);
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function userLogEntries(): UserLogEntryRepository
    {
        return static::getContainer()->get(UserLogEntryRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
