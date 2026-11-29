<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Public API reads must not expose content that the web response would hide:
 * nodes under a "deny" realm, blocks of a page under a "hide blocks" realm,
 * and private documents.
 *
 * Node and Document have no API operation in this application: they are read
 * through API Platform's Doctrine ORM providers, which apply the same query
 * extensions as an enabled endpoint would.
 */
final class ApiCollectionVisibilityTest extends ApiTestCase
{
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get('cache.app')->clear();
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
        static::getContainer()->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testAnonymousReadsExcludeDenyRealmNode(): void
    {
        $page = $this->createPublishedSource('Page');
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_DENY);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);

        self::assertSame(0, $this->countNodesSources((string) $page->getTitle()), 'A deny realm node must not be listed in /api/nodes_sources.');
        self::assertNotContains($page->getNode()->getId(), $this->listNodeIds(), 'A deny realm node must not be listed in /api/nodes.');
    }

    public function testAnonymousReadsHideBlocksOfHideBlocksRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $block = $this->createPublishedSource('BasicBlock', $page->getNode());
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $block->getNode(), RealmInterface::INHERITANCE_AUTO);

        self::assertSame(0, $this->countNodesSources((string) $block->getTitle()), 'Blocks of a hide-blocks realm page must not be listed.');
        self::assertNotContains($block->getNode()->getId(), $this->listNodeIds(), 'Block nodes of a hide-blocks realm page must not be listed.');
    }

    public function testAnonymousReadsKeepReachablePageOfHideBlocksRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);

        self::assertSame(1, $this->countNodesSources((string) $page->getTitle()), 'The reachable page itself stays listed.');
        self::assertContains($page->getNode()->getId(), $this->listNodeIds(), 'The reachable page node stays listed.');
    }

    public function testAnonymousCannotListOrReadPrivateDocument(): void
    {
        $document = (new Document())
            ->setFilename('private-document-'.uniqid().'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('private-test')
            ->setPrivate(true);
        $this->persist($document);

        $documentIds = array_map(
            fn (Document $document) => $document->getId(),
            [...$this->provider('collection')->provide(new GetCollection(class: Document::class, paginationEnabled: false))]
        );
        self::assertNotContains($document->getId(), $documentIds, 'Private documents must not be listed.');

        $item = $this->provider('item')->provide(
            new Get(class: Document::class, uriVariables: ['id' => new Link(fromClass: Document::class, identifiers: ['id'])]),
            ['id' => $document->getId()]
        );
        self::assertNull($item, 'A private document must not be found (404).');
    }

    private function countNodesSources(string $title): ?int
    {
        $response = static::createClient()->request('GET', '/api/nodes_sources', ['query' => ['title' => $title]]);
        self::assertResponseIsSuccessful();

        return $response->toArray(false)['hydra:totalItems'] ?? null;
    }

    /**
     * @return list<int|string|null>
     */
    private function listNodeIds(): array
    {
        $nodes = $this->provider('collection')->provide(new GetCollection(class: Node::class, paginationEnabled: false));

        return array_map(fn (Node $node) => $node->getId(), [...$nodes]);
    }

    private function provider(string $type): object
    {
        return static::getContainer()->get(sprintf('api_platform.doctrine.orm.state.%s_provider', $type));
    }

    private function createPublishedSource(string $nodeTypeName, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setStatus(NodeStatus::PUBLISHED);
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
        $realm->setName('visibility-realm-'.uniqid());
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
        static::getContainer()->get('cache.app')->clear();
    }

    private function persist(Document|Realm|RealmNode $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, (int) $entity->getId()];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
