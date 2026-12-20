<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/nodes/{id}/translate` (NodeTranslatorService): the node is read as the node item (404 outside the
 * chroot), then TRANSLATE is voted on it and on each translated descendant.
 */
final class NodeTranslateTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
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
        $this->connection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testTranslatesOnceWithTheNodeAndItsEtag(): void
    {
        $node = $this->createNode();

        $response = $this->request($node, Persona::EDITOR, ['to' => 'fr']);
        self::assertResponseStatusCodeSame(200);
        $result = $response->toArray();
        self::assertSame($node, $result['id']);
        self::assertContains('fr', array_column($result['sources'], 'locale'));
        self::assertNotEmpty($response->getHeaders()['etag'][0] ?? null);
        self::assertSame(['en', 'fr'], $this->locales($node));

        $problem = $this->request($node, Persona::EDITOR, ['to' => 'fr'])->toArray(false);
        self::assertProblemJson(422);
        self::assertSame(['translation'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testOffspringResumesAnInterruptedTranslation(): void
    {
        $parent = $this->createNode();
        $translatedChild = $this->createNode($parent);
        $child = $this->createNode($parent);
        $this->request($translatedChild, Persona::EDITOR, ['to' => 'fr']);
        self::assertResponseStatusCodeSame(200);

        $result = $this->request($parent, Persona::EDITOR, ['to' => 'fr', 'offspring' => true], '?dryRun=1')->toArray();
        self::assertSame(['nodes/'.$parent.'/sources/fr', 'nodes/'.$child.'/sources/fr'], array_keys($result['changes']));

        $this->request($parent, Persona::EDITOR, ['to' => 'fr', 'offspring' => true]);
        self::assertResponseStatusCodeSame(200);
        foreach ([$parent, $translatedChild, $child] as $id) {
            self::assertSame(['en', 'fr'], $this->locales($id), (string) $id);
        }
    }

    public function testChrootedTranslatorIsLimitedToItsChroot(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $outside = $this->createNode();
        $inside = $this->createNode((int) $chroot->getId());

        $this->request($outside, Persona::EDITOR_CHROOTED, ['to' => 'fr']);
        self::assertProblemJson(404);
        // A chrooted user may not define the title of its own chroot.
        $this->request((int) $chroot->getId(), Persona::EDITOR_CHROOTED, ['to' => 'fr', 'offspring' => true]);
        self::assertProblemJson(403);
        self::assertSame(['en'], $this->locales($outside));

        $this->request($inside, Persona::EDITOR_CHROOTED, ['to' => 'fr']);
        self::assertResponseStatusCodeSame(200);
    }

    public function testReadOnlyTokenMayOnlyDryRunAndIsWarnedOfTheFallback(): void
    {
        $node = $this->createNode();

        $this->request($node, Persona::EDITOR, ['to' => 'fr'], readOnly: true);
        self::assertProblemJson(403);

        // The node has no `fr` node-source to copy: the default translation one is copied instead.
        $result = $this->request($node, Persona::EDITOR, ['from' => 'fr', 'to' => 'fr'], '?dryRun=1', readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nodes/'.$node.'/sources/fr' => ['from' => null, 'to' => 'en']], $result['changes']);
        self::assertCount(1, $result['warnings']);
        self::assertSame(['en'], $this->locales($node));
    }

    public function testUnknownLocaleIsAViolation(): void
    {
        $node = $this->createNode();

        foreach (['to' => ['to' => 'xx'], 'from' => ['from' => 'xx', 'to' => 'fr']] as $property => $body) {
            $problem = $this->request($node, Persona::EDITOR, $body)->toArray(false);
            self::assertProblemJson(422);
            self::assertSame([$property], array_column($problem['violations'], 'propertyPath'), $property);
        }
        self::assertSame(['en'], $this->locales($node));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(int $node, Persona $persona, array $body, string $query = '', bool $readOnly = false): ResponseInterface
    {
        $this->em()->clear();

        return self::createClient()->request('POST', '/api/admin/nodes/'.$node.'/translate'.$query, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => (object) $body,
        ]);
    }

    /**
     * @return list<string> locales of the node-sources of the node, sorted
     */
    private function locales(int $node): array
    {
        return $this->connection()->fetchFirstColumn('SELECT t.locale FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE ns.node_id = ? ORDER BY t.locale', [$node]);
    }

    private function createNode(?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($type);
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $translation,
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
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
