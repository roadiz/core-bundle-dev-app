<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Public API reads must not expose content that the web response would hide:
 * nodes under a "deny" realm, blocks of a page under a "hide blocks" realm,
 * and private documents.
 */
final class ApiCollectionVisibilityTest extends ApiTestCase
{
    /**
     * @var list<array{class-string, int}>
     */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearCache();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: children before parents, realm nodes before realms.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $this->clearCache();

        parent::tearDown();
    }

    public function testAnonymousReadsExcludeDenyRealmNode(): void
    {
        $page = $this->createPublishedSource('Page');
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_DENY);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);

        self::assertSame(0, $this->countNodesSources((string) $page->getTitle()), 'A deny realm node must not be listed.');
        self::assertSame(404, $this->status('/api/pages/' . $page->getId()), 'A deny realm page must not be read.');
        self::assertSame(404, $this->status('/api/ns_nodes/' . $page->getNode()->getId()), 'A deny realm node must not be read.');
    }

    public function testAnonymousReadsHideBlocksOfHideBlocksRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $block = $this->createPublishedSource('BasicBlock', $page->getNode());
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $block->getNode(), RealmInterface::INHERITANCE_AUTO);

        self::assertSame(0, $this->countNodesSources((string) $block->getTitle()), 'Blocks of a hide-blocks realm page must not be listed.');
        self::assertSame(404, $this->status('/api/basic_blocks/' . $block->getId()), 'A hidden block must not be read.');
        self::assertSame(404, $this->status('/api/ns_nodes/' . $block->getNode()->getId()), 'A hidden block node must not be read.');
    }

    public function testAnonymousReadsKeepReachablePageOfHideBlocksRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);

        self::assertSame(1, $this->countNodesSources((string) $page->getTitle()), 'The reachable page itself stays listed.');
        self::assertSame(200, $this->status('/api/ns_nodes/' . $page->getNode()->getId()), 'The reachable page node stays readable.');
    }

    public function testAnonymousCannotListOrReadPrivateDocument(): void
    {
        $document = (new Document())
            ->setFilename('private-document-' . uniqid() . '.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('private-test')
            ->setPrivate(true);
        $this->persist($document);

        $response = static::createClient()->request('GET', '/api/documents', [
            'query' => ['filename' => $document->getFilename()],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $response->toArray(false)['hydra:totalItems'] ?? null, 'Private documents must not be listed.');
        self::assertSame(404, $this->status('/api/documents/' . $document->getId()), 'A private document must not be read.');
    }

    private function countNodesSources(string $title): ?int
    {
        $response = static::createClient()->request('GET', '/api/nodes_sources', ['query' => ['title' => $title]]);
        self::assertResponseIsSuccessful();

        return $response->toArray(false)['hydra:totalItems'] ?? null;
    }

    private function status(string $url): int
    {
        return static::createClient()->request('GET', $url)->getStatusCode();
    }

    private function createPublishedSource(string $nodeTypeName, ?Node $parent = null): NodesSources
    {
        $nodeType = $this->service(NodeTypes::class)->get($nodeTypeName);
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertInstanceOf(Translation::class, $translation);

        $source = $this->service(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setStatus(Node::PUBLISHED);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * A role realm without role is granted to nobody.
     */
    private function createRealm(string $behaviour): Realm
    {
        $realm = new Realm();
        $realm->setName('visibility-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour($behaviour);
        $this->persist($realm);

        return $realm;
    }

    private function attachRealm(Realm $realm, Node $node, string $inheritanceType): void
    {
        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType($inheritanceType);
        $this->persist($realmNode);
        $this->clearCache();
    }

    private function persist(Document|Realm|RealmNode $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, (int) $entity->getId()];
    }

    private function clearCache(): void
    {
        $cache = static::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
