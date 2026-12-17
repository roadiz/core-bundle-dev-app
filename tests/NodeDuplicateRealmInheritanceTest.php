<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\RealmNodeInheritanceSubscriber;
use RZ\Roadiz\CoreBundle\Message\ApplyRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\ApplyRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Message\Handler\CleanRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Message\Handler\SearchRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Message\SearchRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicator;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A duplicated subtree inside a realm stays protected whatever the order
 * async workers handle the realm inheritance messages in.
 */
final class NodeDuplicateRealmInheritanceTest extends KernelTestCase
{
    public function testDuplicateStaysProtectedWhenApplyRunsBeforeClean(): void
    {
        $ancestor = $this->createNode();
        $source = $this->createNode($ancestor);
        $child = $this->createNode($source);

        $realmId = $this->createRealm([
            [$ancestor, RealmInterface::INHERITANCE_ROOT],
            [$source, RealmInterface::INHERITANCE_AUTO],
            [$child, RealmInterface::INHERITANCE_AUTO],
        ])->getId();

        $duplicate = (new NodeDuplicator(
            $source,
            $this->em(),
            self::getContainer()->get(NodeNamePolicyInterface::class),
        ))->duplicate();
        $duplicateId = $duplicate->getId();
        $duplicatedChild = $duplicate->getChildren()->first();
        self::assertInstanceOf(Node::class, $duplicatedChild);
        $duplicatedChildId = $duplicatedChild->getId();

        // NodeCreatedEvent on the duplicate: collect the messages it leads to.
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->messages[] = $envelope->getMessage();

                return $envelope;
            }
        };
        $container = self::getContainer();
        (new SearchRealmNodeInheritanceMessageHandler(
            $container->get(ManagerRegistry::class),
            $container->get(HandlerFactoryInterface::class),
            $container->get(AllStatusesNodeRepository::class),
            $bus,
            new NullLogger(),
        ))(new SearchRealmNodeInheritanceMessage($duplicateId));

        // Two workers: every Apply is handled before any Clean.
        $apply = $container->get(ApplyRealmNodeInheritanceMessageHandler::class);
        $clean = $container->get(CleanRealmNodeInheritanceMessageHandler::class);
        foreach ($bus->messages as $message) {
            if ($message instanceof ApplyRealmNodeInheritanceMessage) {
                $apply($message);
            }
        }
        foreach ($bus->messages as $message) {
            if ($message instanceof CleanRealmNodeInheritanceMessage) {
                $clean($message);
            }
        }

        $this->em()->clear();
        foreach ([$duplicateId, $duplicatedChildId] as $nodeId) {
            self::assertCount(1, $this->em()->getRepository(RealmNode::class)->findBy([
                'node' => $nodeId,
                'realm' => $realmId,
            ]), 'Duplicated node '.$nodeId.' must stay in the realm');
        }
    }

    public function testCleanStillRemovesRealmLeftByAncestor(): void
    {
        $ancestor = $this->createNode();
        $source = $this->createNode($ancestor);
        $nestedRoot = $this->createNode($source);
        $nestedChild = $this->createNode($nestedRoot);

        $realm = $this->createRealm([
            [$ancestor, RealmInterface::INHERITANCE_ROOT],
            [$source, RealmInterface::INHERITANCE_AUTO],
            [$nestedRoot, RealmInterface::INHERITANCE_ROOT],
            [$nestedChild, RealmInterface::INHERITANCE_AUTO],
        ]);
        $realmId = $realm->getId();
        $ancestorId = $ancestor->getId();
        $rows = $this->em()->getRepository(RealmNode::class);

        // The ancestor leaves the realm (NodeLeftRealmEvent): like RealmNodeController,
        // the Clean message may be handled before the removal is flushed.
        $this->em()->remove($rows->findOneBy(['node' => $ancestor, 'realm' => $realm]) ?? throw new \LogicException());
        self::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class)(
            new CleanRealmNodeInheritanceMessage($ancestorId, $realmId)
        );

        $this->em()->flush();
        $this->em()->clear();
        self::assertCount(0, $rows->findBy(['node' => $ancestorId, 'realm' => $realmId]));
        self::assertCount(0, $rows->findBy(['node' => $source->getId(), 'realm' => $realmId]));
        self::assertCount(1, $rows->findBy(['node' => $nestedRoot->getId(), 'realm' => $realmId]));
        self::assertCount(1, $rows->findBy(['node' => $nestedChild->getId(), 'realm' => $realmId]));
    }

    public function testCleanHandledAfterRootRejoinKeepsTheRealm(): void
    {
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $realm = $this->createRealm([
            [$parent, RealmInterface::INHERITANCE_ROOT],
            [$child, RealmInterface::INHERITANCE_AUTO],
        ]);
        $realmId = $realm->getId();
        $parentId = $parent->getId();
        $childId = $child->getId();
        $rows = $this->em()->getRepository(RealmNode::class);

        // The parent leaves the realm, as RealmNodeController does.
        $left = $rows->findOneBy(['node' => $parent, 'realm' => $realm]) ?? throw new \LogicException();
        $this->em()->remove($left);
        $clean = $this->leftRealmMessage($left);
        $this->em()->flush();

        // It joins the realm again before a worker handles the Clean message.
        $this->em()->persist((new RealmNode())->setNode($parent)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_ROOT));
        $this->em()->flush();
        self::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class)($clean);

        $this->em()->clear();
        self::assertCount(1, $rows->findBy(['node' => $parentId, 'realm' => $realmId]));
        self::assertCount(1, $rows->findBy(['node' => $childId, 'realm' => $realmId]));
    }

    public function testCleanHandledBeforeLeaveFlushStillRemovesTheRealm(): void
    {
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $realm = $this->createRealm([
            [$parent, RealmInterface::INHERITANCE_ROOT],
            [$child, RealmInterface::INHERITANCE_AUTO],
        ]);
        $realmId = $realm->getId();
        $parentId = $parent->getId();
        $childId = $child->getId();
        $rows = $this->em()->getRepository(RealmNode::class);

        $left = $rows->findOneBy(['node' => $parent, 'realm' => $realm]) ?? throw new \LogicException();
        $this->em()->remove($left);
        self::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class)($this->leftRealmMessage($left));
        $this->em()->flush();

        $this->em()->clear();
        self::assertCount(0, $rows->findBy(['node' => $parentId, 'realm' => $realmId]));
        self::assertCount(0, $rows->findBy(['node' => $childId, 'realm' => $realmId]));
    }

    /**
     * The Clean message RealmNodeInheritanceSubscriber sends when the realm node leaves its realm.
     */
    private function leftRealmMessage(RealmNode $left): CleanRealmNodeInheritanceMessage
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->messages[] = $envelope->getMessage();

                return $envelope;
            }
        };
        (new RealmNodeInheritanceSubscriber($bus))->onNodeLeftRealm(new NodeLeftRealmEvent($left));
        $message = $bus->messages[0] ?? null;
        self::assertInstanceOf(CleanRealmNodeInheritanceMessage::class, $message);

        return $message;
    }

    /**
     * @param list<array{Node, string}> $realmNodes
     */
    private function createRealm(array $realmNodes): Realm
    {
        $realm = new Realm();
        $realm->setName('duplicate-inheritance-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $this->em()->persist($realm);
        foreach ($realmNodes as [$node, $type]) {
            $this->em()->persist((new RealmNode())->setNode($node)->setRealm($realm)->setInheritanceType($type));
        }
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

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
