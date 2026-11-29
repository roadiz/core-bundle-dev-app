<?php

declare(strict_types=1);

namespace App\Tests;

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
 * Public API collections must not list content that the web response would hide:
 * blocks of a page under a "hide blocks" realm, and private documents.
 * Web responses must not expose them either, through references, tree walkers or documents fields.
 */
final class ApiCollectionVisibilityTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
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

    public function testAnonymousNodesSourcesCollectionHidesBlocksOfHideBlocksRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $block = $this->createPublishedSource('BasicBlock', $page->getNode());

        $realm = new Realm();
        $realm->setName('hide-blocks-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $realm->setRole('ROLE_NEVER_GRANTED_TO_ANONYMOUS');
        $this->persist($realm);
        $this->attachRealm($realm, $page->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $block->getNode(), RealmInterface::INHERITANCE_AUTO);
        static::getContainer()->get('cache.app')->clear();

        self::assertSame(0, $this->countNodesSources((string) $block->getTitle()), 'Blocks of a hide-blocks realm page must not be listed.');
        self::assertSame(1, $this->countNodesSources((string) $page->getTitle()), 'The reachable page itself stays listed.');
    }

    public function testAnonymousCannotListOrReadPrivateDocument(): void
    {
        $document = $this->createDocument(private: true);

        $client = static::createClient();
        $response = $client->request('GET', '/api/documents', ['query' => ['private' => 'true']]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $response->toArray(false)['hydra:totalItems'] ?? null, 'Private documents must not be listed.');

        $client->request('GET', '/api/documents/'.$document->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnonymousWebResponseWalkerHidesBlockOfHideBlocksRealm(): void
    {
        $hiddenPage = $this->createPublishedSource('Page');
        $hiddenGroup = $this->createPublishedSource('GroupBlock', $hiddenPage->getNode());
        $hiddenBlock = $this->createPublishedSource('BasicBlock', $hiddenGroup->getNode());
        $hiddenBlock->getNode()->setVisible(true);
        $this->em()->flush();

        $realm = new Realm();
        $realm->setName('hide-blocks-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $realm->setRole('ROLE_NEVER_GRANTED_TO_ANONYMOUS');
        $this->persist($realm);
        $this->attachRealm($realm, $hiddenPage->getNode(), RealmInterface::INHERITANCE_ROOT);
        $this->attachRealm($realm, $hiddenGroup->getNode(), RealmInterface::INHERITANCE_AUTO);
        $this->attachRealm($realm, $hiddenBlock->getNode(), RealmInterface::INHERITANCE_AUTO);

        // A public page aliasing the hidden group: the alias walker resolves it through a nodes reference, then walks its children.
        $publicPage = $this->createPublishedSource('Page');
        $alias = $this->createPublishedSource('AliasBlock', $publicPage->getNode());
        $alias->getNode()->setVisible(true);
        $this->persist((new NodesToNodes($alias->getNode(), $hiddenGroup->getNode()))->setFieldName('block')->setPosition(1));
        static::getContainer()->get('cache.app')->clear();

        $content = $this->requestWebResponse($publicPage);
        self::assertStringContainsString((string) $alias->getTitle(), $content, 'The alias block itself is walked.');
        self::assertStringNotContainsString((string) $hiddenBlock->getTitle(), $content, 'A block of a hide-blocks realm page must not be walked.');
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
        $this->persist((new NodesToNodes($publicPage->getNode(), $hiddenBlock->getNode()))->setFieldName('node_references')->setPosition(1));
        static::getContainer()->get('cache.app')->clear();

        $blockId = '"/api/basic_blocks/'.$hiddenBlock->getId().'"';
        // A first anonymous request without password must not decide for the next ones.
        self::assertStringNotContainsString($blockId, $this->requestWebResponse($publicPage), 'Without password, the referenced block is hidden.');
        self::assertStringContainsString($blockId, $this->requestWebResponse($publicPage, ['password' => 'hide-blocks-secret']), 'With the realm password, the referenced block is shown.');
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

        $content = json_encode($response->toArray(false), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return $content;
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

    private function attachRealm(Realm $realm, Node $node, string $inheritanceType): void
    {
        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType($inheritanceType);
        $this->persist($realmNode);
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
