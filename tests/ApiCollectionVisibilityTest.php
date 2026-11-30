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
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Public API reads must not expose content that the web response would hide:
 * nodes under a "deny" realm, blocks of a page under a "hide blocks" realm,
 * and private documents.
 * Web responses must not expose them either, through references or documents fields.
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
        $document = $this->createDocument(private: true);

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

    public function testAnonymousWebResponseHidesDenyRealmNodeInReferences(): void
    {
        $deniedPage = $this->createPublishedSource('Page');
        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $deniedPage->getNode(), RealmInterface::INHERITANCE_ROOT);

        $publicPage = $this->createPublishedSource('Page');
        $this->persist((new NodesToNodes($publicPage->getNode(), $deniedPage->getNode()))->setFieldName('node_references'));
        static::getContainer()->get('cache.app')->clear();

        $content = $this->requestWebResponse($publicPage);
        self::assertStringNotContainsString('"/api/pages/'.$deniedPage->getId().'"', $content, 'A deny realm node must not be exposed through references.');
    }

    public function testAnonymousWebResponseHidesBlockOfHideBlocksRealmInReferences(): void
    {
        $hiddenPage = $this->createPublishedSource('Page');
        $hiddenBlock = $this->createPublishedSource('BasicBlock', $hiddenPage->getNode());
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->attachRealm($realm, $hiddenPage->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $hiddenBlock->getNode(), RealmInterface::INHERITANCE_AUTO);

        // A public page referencing both the hide-blocks page and one of its blocks.
        $publicPage = $this->createPublishedSource('Page');
        $this->persist((new NodesToNodes($publicPage->getNode(), $hiddenPage->getNode()))->setFieldName('node_references'));
        $this->persist((new NodesToNodes($publicPage->getNode(), $hiddenBlock->getNode()))->setFieldName('node_references'));
        static::getContainer()->get('cache.app')->clear();

        $content = $this->requestWebResponse($publicPage);
        self::assertStringContainsString('"/api/pages/'.$hiddenPage->getId().'"', $content, 'The reachable page of a hide-blocks realm stays referenced.');
        self::assertStringNotContainsString('"/api/basic_blocks/'.$hiddenBlock->getId().'"', $content, 'A block of a hide-blocks realm page must not be referenced.');
    }

    public function testAnonymousWebResponseHidesPrivateDocumentsOfDocumentsField(): void
    {
        $page = $this->createPublishedSource('Page');
        $public = $this->createDocument(private: false);
        $private = $this->createDocument(private: true);
        foreach ([$public, $private] as $position => $document) {
            $this->persist((new NodesSourcesDocuments($page, $document))->setFieldName('pictures')->setPosition($position + 1));
        }

        $content = $this->requestWebResponse($page);
        self::assertStringContainsString('"/api/documents/'.$public->getId().'"', $content, 'Public documents of a documents field stay exposed.');
        self::assertStringNotContainsString('"/api/documents/'.$private->getId().'"', $content, 'Private documents of a documents field must not be exposed.');
    }

    public function testPasswordHideBlocksRealmIsEvaluatedForEachRequestInReferences(): void
    {
        $hiddenPage = $this->createPublishedSource('Page');
        $hiddenBlock = $this->createPublishedSource('BasicBlock', $hiddenPage->getNode());

        $realm = new Realm();
        $realm->setName('password-hide-blocks-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_PLAIN_PASSWORD);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $realm->setPlainPassword('hide-blocks-secret');
        $this->persist($realm);
        $this->attachRealm($realm, $hiddenPage->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $hiddenBlock->getNode(), RealmInterface::INHERITANCE_AUTO);

        $publicPage = $this->createPublishedSource('Page');
        $this->persist((new NodesToNodes($publicPage->getNode(), $hiddenBlock->getNode()))->setFieldName('node_references'));
        static::getContainer()->get('cache.app')->clear();

        $blockId = '"/api/basic_blocks/'.$hiddenBlock->getId().'"';
        // A first anonymous request without password must not decide for the next ones.
        self::assertStringNotContainsString($blockId, $this->requestWebResponse($publicPage), 'Without password, the referenced block is hidden.');
        self::assertStringContainsString($blockId, $this->requestWebResponse($publicPage, ['password' => 'hide-blocks-secret']), 'With the realm password, the referenced block is shown.');
    }

    /**
     * A page guarded by a password realm challenges the visitor.
     */
    public function testPasswordRealmChallengesPage(): void
    {
        $page = $this->createPublishedSource('Page');
        $this->attachRealm($this->createPasswordDenyRealm(), $page->getNode(), RealmInterface::INHERITANCE_ROOT);
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $page,
        ]);

        $this->assertPasswordChallenge($path);
    }

    /**
     * The home page itself must challenge the visitor too, instead of hiding behind a 404.
     */
    public function testPasswordRealmChallengesHomePage(): void
    {
        $home = $this->createPublishedSource('Page');
        $home->getNode()->setHome(true);
        $this->em()->flush();
        $this->attachRealm($this->createPasswordDenyRealm(), $home->getNode(), RealmInterface::INHERITANCE_ROOT);

        $this->assertPasswordChallenge('/');
        $this->assertPasswordChallenge('/'.$home->getTranslation()->getLocale());
    }

    private function createPasswordDenyRealm(): Realm
    {
        $realm = new Realm();
        $realm->setName('password-deny-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_PLAIN_PASSWORD);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setPlainPassword('not-sent-by-anonymous');
        $this->persist($realm);

        return $realm;
    }

    private function assertPasswordChallenge(string $path): void
    {
        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path],
        ]);

        self::assertResponseStatusCodeSame(401, sprintf('Path "%s" must answer 401.', $path));
        self::assertStringStartsWith('PasswordQuery', $response->getHeaders(false)['www-authenticate'][0] ?? '');
    }

    private function requestWebResponse(NodesSources $source, array $query = []): string
    {
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
        ]);
        // Entities created by the test have no object manager injected: let the request load them.
        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/web_response_by_path', ['query' => ['path' => $path, ...$query]]);
        self::assertResponseIsSuccessful();

        return json_encode($response->toArray(false), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private function createDocument(bool $private): Document
    {
        $document = (new Document())
            ->setFilename(($private ? 'private' : 'public').'-document-'.uniqid().'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('private-test')
            ->setPrivate($private);
        $this->persist($document);

        return $document;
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
        $source->setPublishedAt(new \DateTime('-1 day'));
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

    private function persist(Document|Realm|RealmNode|NodesToNodes|NodesSourcesDocuments $entity): void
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
