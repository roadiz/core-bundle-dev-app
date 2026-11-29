<?php

declare(strict_types=1);

namespace App\Tests;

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
 * Public API collections must not list content that the web response would hide:
 * blocks of a page under a "hide blocks" realm, and private documents.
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
        $document = (new Document())
            ->setFilename('private-document-'.uniqid().'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('private-test')
            ->setPrivate(true);
        $this->persist($document);

        $client = static::createClient();
        $response = $client->request('GET', '/api/documents', ['query' => ['private' => 'true']]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $response->toArray(false)['hydra:totalItems'] ?? null, 'Private documents must not be listed.');

        $client->request('GET', '/api/documents/'.$document->getId());
        self::assertResponseStatusCodeSame(404);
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
