<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicator;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class NodeDuplicatorServiceTest extends KernelTestCase
{
    public function testServiceDuplicatesLikeConstructedDuplicator(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $legacySource = $this->createPublishedNodeWithChild($parent, $realm);
        $serviceSource = $this->createPublishedNodeWithChild($parent, $realm);

        $legacy = (new NodeDuplicator(
            $legacySource,
            $this->em(),
            self::getContainer()->get(NodeNamePolicyInterface::class),
        ))->duplicate();
        $fromService = $this->duplicator()->duplicate($serviceSource);

        self::assertSame($this->describe($legacy, $realm), $this->describe($fromService, $realm));
        self::assertSame([
            'status' => NodeStatus::DRAFT,
            'children' => 1,
            'realms' => [RealmInterface::INHERITANCE_ROOT],
            'childRealms' => [RealmInterface::INHERITANCE_AUTO],
        ], $this->describe($fromService, $realm));
        self::assertSame($parent->getId(), $fromService->getParent()?->getId());
        self::assertNotSame($serviceSource->getId(), $fromService->getId());
    }

    public function testSuccessiveCallsDoNotMixNodes(): void
    {
        $firstParent = $this->createNode();
        $secondParent = $this->createNode();
        $first = $this->createNode($firstParent);
        $second = $this->createNode($secondParent);
        $duplicator = $this->duplicator();

        $firstCopy = $duplicator->duplicate($first);
        $secondCopy = $duplicator->duplicate($second);

        self::assertSame($firstParent->getId(), $firstCopy->getParent()?->getId());
        self::assertSame($secondParent->getId(), $secondCopy->getParent()?->getId());
        self::assertNotSame($firstCopy->getId(), $secondCopy->getId());
    }

    public function testDuplicateWithoutNodeThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No node to duplicate.');

        $this->duplicator()->duplicate();
    }

    /**
     * @return array{status: NodeStatus, children: int, realms: list<string>, childRealms: list<string>}
     */
    private function describe(Node $node, Realm $realm): array
    {
        $child = $node->getChildren()->first();
        self::assertInstanceOf(Node::class, $child);

        return [
            'status' => $node->getStatus(),
            'children' => $node->getChildren()->count(),
            'realms' => $this->realmTypes($node, $realm),
            'childRealms' => $this->realmTypes($child, $realm),
        ];
    }

    /**
     * @return list<string>
     */
    private function realmTypes(Node $node, Realm $realm): array
    {
        $rows = $this->em()->getRepository(RealmNode::class)->findBy(['node' => $node, 'realm' => $realm]);

        return array_map(fn (RealmNode $row): string => $row->getInheritanceType(), $rows);
    }

    private function createPublishedNodeWithChild(Node $parent, Realm $realm): Node
    {
        $node = $this->createNode($parent);
        $child = $this->createNode($node);
        $node->setStatus(NodeStatus::PUBLISHED);
        $this->em()->persist((new RealmNode())->setNode($node)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_ROOT));
        $this->em()->persist((new RealmNode())->setNode($child)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_AUTO));
        $this->em()->flush();

        return $node;
    }

    private function createRealm(): Realm
    {
        $realm = new Realm();
        $realm->setName('duplicator-service-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole('ROLE_DUPLICATOR_SERVICE_TEST');
        $this->em()->persist($realm);
        $this->em()->flush();

        return $realm;
    }

    private function createNode(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
    }

    private function duplicator(): NodeDuplicator
    {
        return self::getContainer()->get(NodeDuplicator::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
