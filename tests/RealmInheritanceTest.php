<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber\RealmCacheInvalidationSubscriber;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\RealmNodesBulkWrittenEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\RealmNodeInheritanceSubscriber;
use RZ\Roadiz\CoreBundle\Form\RealmNodeType;
use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\CleanRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolver;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicator;
use RZ\Roadiz\CoreBundle\Node\NodeMover;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\Message\SolrReindexMessage;
use RZ\Roadiz\CoreBundle\SearchEngine\Subscriber\SolariumSubscriber;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Inherited realm nodes are written as soon as the change is saved, without waiting for an async worker: the
 * messages sent to the async transport are never handled here, unless a test handles one explicitly.
 */
final class RealmInheritanceTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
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

    public function testPublishedChildCreatedUnderProtectedParent(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);

        $child = $this->createNode($parent);

        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    /**
     * As AbstractSingleNodeTypeController::addAction does: NodeCreatedEvent is dispatched before the flush.
     */
    public function testNodeCreatedWithEventsBeforeFlushUnderProtectedParent(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);

        $node = $this->generate($parent)->getNode();
        $this->dispatch(new NodeCreatedEvent($node));
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        $this->assertRealmNode($node, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testExceptionBeforeFlushSavesNothing(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);
        $rowCount = \count($this->em()->getRepository(RealmNode::class)->findBy(['realm' => $realm->getId()]));

        $source = $this->generate($parent);
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = function (): void {
            throw new \RuntimeException('Refused by a subscriber.');
        };
        $dispatcher->addListener(NodeCreatedEvent::class, $listener, 100);
        try {
            $this->dispatch(new NodeCreatedEvent($source->getNode()));
            self::fail('The subscriber exception is thrown.');
        } catch (\RuntimeException) {
        } finally {
            $dispatcher->removeListener(NodeCreatedEvent::class, $listener);
        }

        $this->em()->clear();
        self::assertNull($this->em()->getRepository(Node::class)->findOneBy(['nodeName' => $source->getNode()->getNodeName()]));
        self::assertCount($rowCount, $this->em()->getRepository(RealmNode::class)->findBy(['realm' => $realm->getId()]));
    }

    /**
     * A ROOT realm node on a large saved subtree: realm nodes are written in bulk, a few queries per tree level.
     */
    public function testRootJoinedOnLargeSubtreeIsBulkWritten(): void
    {
        $realm = $this->createRealm();
        $root = $this->createNode();
        $connection = $this->em()->getConnection();
        $prefix = 'bulk-' . uniqid();
        for ($i = 0; $i < 40; ++$i) {
            $child = $this->bareNode($prefix . '-' . $i, $root);
            for ($j = 0; $j < 50; ++$j) {
                $this->bareNode($prefix . '-' . $i . '-' . $j, $child, 0 === $j % 10 ? 'BasicBlock' : 'Page');
            }
        }
        $this->em()->flush();
        $this->em()->clear();
        $root = $this->em()->find(Node::class, $root->getId()) ?? throw new \LogicException();
        $realm = $this->em()->find(Realm::class, $realm->getId()) ?? throw new \LogicException();

        $questions = fn (): int => (int) $connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
        $before = $questions();
        $memory = memory_get_usage();
        $start = microtime(true);
        $this->join($root, $realm);
        $queries = $questions() - $before;
        $duration = microtime(true) - $start;
        $memoryGrowth = memory_get_usage() - $memory;

        self::assertSame(2041, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM realms_nodes WHERE realm_id = ?',
            [$realm->getId()]
        ));
        self::assertLessThan(40, $queries, 'No query per node.');
        self::assertLessThan(20.0, $duration);
        self::assertLessThan(32 * 1024 * 1024, $memoryGrowth, 'No entity per descendant.');

        // The database removes the subtree with its root.
        $connection->executeStatement('DELETE FROM nodes WHERE id = ?', [$root->getId()]);
    }

    public function testNodeMovedUnderProtectedParentWithItsOffspring(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);
        $node = $this->createNode();
        $child = $this->createNode($node);

        // As AjaxNodesController::moveAction does.
        static::getContainer()->get(NodeMover::class)->move($node, $parent, 1.0);
        $this->em()->flush();
        $this->dispatch(new NodeUpdatedEvent($node));

        $this->assertRealmNode($node, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testNodeInRealmMovedUnderRootParentPassesItDown(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);
        $node = $this->createNode();
        $child = $this->createNode($node);
        $this->join($node, $realm, RealmInterface::INHERITANCE_NONE);
        self::assertNull($this->realmNode($child, $realm));

        static::getContainer()->get(NodeMover::class)->move($node, $parent, 1.0);
        $this->em()->flush();

        $this->assertRealmNode($node, $realm, RealmInterface::INHERITANCE_NONE);
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testCopyPastedUnderProtectedParentWithItsOffspring(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $this->join($parent, $realm);
        $source = $this->createNode();
        $sourceChild = $this->createNode($source);
        $this->createNode($sourceChild);

        // As AjaxNodesController::pasteAction does.
        $copy = (new NodeDuplicator($source, $this->em(), static::getContainer()->get(NodeNamePolicyInterface::class)))->duplicate();
        static::getContainer()->get(NodeMover::class)->move($copy, $this->em()->find(Node::class, $parent->getId()), 1.0);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $copy->getId()];
        $this->dispatch(new NodeCreatedEvent($copy));

        $copyChild = $copy->getChildren()->first();
        self::assertInstanceOf(Node::class, $copyChild);
        self::assertSame(Node::PUBLISHED, $copyChild->getStatus());
        $copyGrandChild = $copyChild->getChildren()->first();
        self::assertInstanceOf(Node::class, $copyGrandChild);
        $this->assertRealmNode($copy, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($copyChild, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($copyGrandChild, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testRootJoinedOnExistingSubtree(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $grandChild = $this->createNode($child);

        $this->join($parent, $realm);

        $this->assertRealmNode($parent, $realm, RealmInterface::INHERITANCE_ROOT);
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($grandChild, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testLeavingRedundantRootUnderRootAncestorKeepsNodeProtected(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $grandChild = $this->createNode($child);
        $childRealmNode = $this->join($child, $realm);
        $this->join($parent, $realm);

        $this->leaveAndClean($childRealmNode);

        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($grandChild, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testCleanRecreatesAutoRealmNodeRemovedUnderRootAncestor(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $this->join($parent, $realm);
        $autoRealmNode = $this->realmNode($child, $realm) ?? throw new \LogicException();
        $this->em()->remove($autoRealmNode);
        $this->em()->flush();

        static::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class)(
            new CleanRealmNodeInheritanceMessage($child->getId(), $realm->getId(), -1)
        );

        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testAutoRealmNodeReplacedInTheSameFlushIsKept(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $this->join($parent, $realm);
        $em = $this->em();
        $em->remove($this->realmNode($child, $realm) ?? throw new \LogicException());
        $em->persist((new RealmNode())->setNode($child)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_AUTO));
        $em->flush();
        $em->clear();

        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testApplyStopsOnParentCycle(): void
    {
        $realm = $this->createRealm();
        $first = $this->createNode();
        $second = $this->createNode($first);
        $this->join($first, $realm);
        $connection = $this->em()->getConnection();
        // A parent cycle stored in database, out of reach of the entities.
        $connection->executeStatement('UPDATE nodes SET parent_node_id = ? WHERE id = ?', [$second->getId(), $first->getId()]);
        set_time_limit(30);

        try {
            static::getContainer()->get(RealmNodeInheritance::class)->apply($first);
            $this->assertRealmNode($second, $realm, RealmInterface::INHERITANCE_AUTO);
        } finally {
            set_time_limit(0);
            $connection->executeStatement('UPDATE nodes SET parent_node_id = NULL WHERE id = ?', [$first->getId()]);
        }
    }

    /**
     * @dataProvider blockHidingBehaviours
     */
    public function testBlocksOfProtectedPageInheritItsRealm(string $behaviour, string $inheritanceType): void
    {
        $realm = $this->createRealm($behaviour);
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');
        $nestedBlock = $this->createNode($block, 'BasicBlock');
        $childPage = $this->createNode($page);

        $this->join($page, $realm, $inheritanceType);
        $laterBlock = $this->createNode($page, 'BasicBlock');

        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($nestedBlock, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($laterBlock, $realm, RealmInterface::INHERITANCE_AUTO);
        self::assertNull($this->realmNode($childPage, $realm), 'A reachable child does not inherit a NONE realm node.');
    }

    public static function blockHidingBehaviours(): array
    {
        return [
            [RealmInterface::BEHAVIOUR_DENY, RealmInterface::INHERITANCE_NONE],
            [RealmInterface::BEHAVIOUR_HIDE_BLOCKS, RealmInterface::INHERITANCE_NONE],
            [RealmInterface::BEHAVIOUR_DENY, RealmInterface::INHERITANCE_AUTO],
        ];
    }

    public function testBlocksOfNoneBehaviourPageDoNotInheritItsRealm(): void
    {
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_NONE);
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');

        $this->join($page, $realm, RealmInterface::INHERITANCE_NONE);

        self::assertNull($this->realmNode($block, $realm));
    }

    /**
     * @dataProvider nonPropagatingBehaviours
     */
    public function testBlocksOfNonPropagatingRealmPageAreNotListed(string $behaviour): void
    {
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');
        $source = $block->getNodeSources()->first();
        self::assertInstanceOf(NodesSources::class, $source);
        $title = 'block-of-' . $behaviour . '-page-' . uniqid();
        $source->setTitle($title);
        $this->em()->flush();
        $this->join($page, $this->createRealm($behaviour), RealmInterface::INHERITANCE_NONE);
        static::getContainer()->get('cache.app')->clear();

        $response = static::createClient()->request('GET', '/api/nodes_sources', ['query' => ['node.parent' => $page->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($title, $response->getContent(false));
    }

    public static function nonPropagatingBehaviours(): array
    {
        return [[RealmInterface::BEHAVIOUR_DENY], [RealmInterface::BEHAVIOUR_HIDE_BLOCKS]];
    }

    public function testCleaningRootAncestorKeepsBlocksOfPageStillInRealm(): void
    {
        $realm = $this->createRealm();
        $ancestor = $this->createNode();
        $page = $this->createNode($ancestor);
        $block = $this->createNode($page, 'BasicBlock');
        $otherPage = $this->createNode($ancestor);
        $ancestorRealmNode = $this->join($ancestor, $realm);
        // The page also holds the realm on its own.
        $pageRealmNode = $this->realmNode($page, $realm) ?? throw new \LogicException();
        $pageRealmNode->setInheritanceType(RealmInterface::INHERITANCE_NONE);
        $this->em()->flush();

        $this->leaveAndClean($ancestorRealmNode);

        self::assertNull($this->realmNode($otherPage, $realm));
        $this->assertRealmNode($page, $realm, RealmInterface::INHERITANCE_NONE);
        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testCleaningPageNoneRealmNodeRemovesItsBlocks(): void
    {
        $realm = $this->createRealm();
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');
        $pageRealmNode = $this->join($page, $realm, RealmInterface::INHERITANCE_NONE);
        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);

        $this->leaveAndClean($pageRealmNode);

        self::assertNull($this->realmNode($page, $realm));
        self::assertNull($this->realmNode($block, $realm));
    }

    /**
     * Blocks inherit the realm of their page only in a DENY or HIDE_BLOCKS realm: changing the realm behaviour writes
     * or removes their realm nodes in the same flush.
     */
    public function testBehaviourChangeWritesAndRemovesRealmNodesOfBlocks(): void
    {
        $realm = $this->createRealm(RealmInterface::BEHAVIOUR_NONE);
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');
        $nestedBlock = $this->createNode($block, 'BasicBlock');
        $childPage = $this->createNode($page);
        $rootPage = $this->createNode();
        $rootBlock = $this->createNode($rootPage, 'BasicBlock');
        $this->join($page, $realm, RealmInterface::INHERITANCE_NONE);
        $this->join($rootPage, $realm, RealmInterface::INHERITANCE_ROOT);
        self::assertNull($this->realmNode($block, $realm));

        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $this->em()->flush();

        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($nestedBlock, $realm, RealmInterface::INHERITANCE_AUTO);
        self::assertNull($this->realmNode($childPage, $realm), 'A reachable child does not inherit a NONE realm node.');

        $realm->setBehaviour(RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->em()->flush();
        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);

        $realm->setBehaviour(RealmInterface::BEHAVIOUR_NONE);
        $this->em()->flush();
        $this->em()->clear();

        self::assertNull($this->realmNode($block, $realm));
        self::assertNull($this->realmNode($nestedBlock, $realm));
        $this->assertRealmNode($page, $realm, RealmInterface::INHERITANCE_NONE);
        $this->assertRealmNode($rootBlock, $realm, RealmInterface::INHERITANCE_AUTO);
    }

    public function testRealmNodeFormDoesNotOfferAutoInheritance(): void
    {
        $form = static::getContainer()->get('form.factory')->create(RealmNodeType::class, new RealmNode());

        self::assertSame(
            [RealmInterface::INHERITANCE_ROOT, RealmInterface::INHERITANCE_NONE],
            array_values($form->get('inheritanceType')->getConfig()->getOption('choices'))
        );
    }

    public function testTagAwareOffspringCacheSeesNewChild(): void
    {
        $resolver = new CachedNodeOffspringResolver(
            new TagAwareAdapter(new ArrayAdapter()),
            static::getContainer()->get('doctrine'),
        );
        $parent = $this->createNode();
        $resolver->getAllOffspringIds($parent);
        $child = $this->createNode($parent);
        $resolver->purgeOffspringCache($child);

        self::assertContains($child->getId(), $resolver->getAllOffspringIds($parent));
    }

    /**
     * Realm nodes written in bulk raise no Doctrine event: public responses of the nodes they protect are purged too,
     * after the flush when written during one.
     */
    public function testBulkWrittenRealmNodesPurgeReverseProxyCache(): void
    {
        $purged = new \ArrayObject();
        $bus = new class ($purged) implements MessageBusInterface {
            public function __construct(private readonly \ArrayObject $purged)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof PurgeReverseProxyCacheMessage) {
                    $this->purged->append($message->getNodeSourceId());
                }

                return Envelope::wrap($message, $stamps);
            }
        };
        $container = static::getContainer();
        $container->set(RealmCacheInvalidationSubscriber::class, new RealmCacheInvalidationSubscriber(
            new TagAwareAdapter(new ArrayAdapter()),
            $container->get('api_platform.iri_converter'),
            $bus,
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', 'varnish', 'example.test', 3)]),
            new NullLogger(),
            $container->get(RealmNodeRepository::class),
        ));
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $childSourceId = $child->getNodeSources()->first()?->getId() ?? throw new \LogicException();

        $purged->exchangeArray([]);
        $this->join($parent, $realm);
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        self::assertContains($childSourceId, $purged->getArrayCopy(), 'Saved descendant joining a realm in bulk not purged.');

        $this->em()->remove($this->realmNode($child, $realm) ?? throw new \LogicException());
        $this->em()->flush();
        $purged->exchangeArray([]);
        $container->get(RealmNodeInheritance::class)->rebuild();
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        self::assertContains($childSourceId, $purged->getArrayCopy(), 'Realm node rebuilt in bulk not purged.');
    }

    /**
     * Realm nodes written or removed in bulk raise no Doctrine event: their nodes are reported, and reindexed so that
     * their search documents get (or lose) the realm ids.
     */
    public function testBulkWrittenRealmNodesAreReportedAndReindexed(): void
    {
        $container = static::getContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);
        self::assertContains(
            'onRealmNodesBulkWritten',
            array_map(fn ($listener) => \is_array($listener) && $listener[0] instanceof SolariumSubscriber ? $listener[1] : null, $dispatcher->getListeners(RealmNodesBulkWrittenEvent::class)),
            'The search index does not listen to bulk-written realm nodes.'
        );
        // The async transport is not handled in tests: reindex messages are captured as the search subscriber sends them.
        $bus = new class implements MessageBusInterface {
            /** @var list<int> */
            public array $nodeIds = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $message = $envelope->getMessage();
                if ($message instanceof SolrReindexMessage && Node::class === $message->getClassname()) {
                    $this->nodeIds[] = (int) $message->getIdentifier();
                }

                return $envelope;
            }
        };
        $solarium = new SolariumSubscriber($bus, null, $container->get(NodeRepository::class));
        $reported = new \ArrayObject();
        $listener = function (RealmNodesBulkWrittenEvent $event) use ($reported, $solarium): void {
            foreach ($event->getNodeIds() as $nodeId) {
                $reported->append($nodeId);
            }
            $solarium->onRealmNodesBulkWritten($event);
        };
        $dispatcher->addListener(RealmNodesBulkWrittenEvent::class, $listener);
        try {
            $realm = $this->createRealm();
            $parent = $this->createNode();
            $child = $this->createNode($parent);
            $grandChild = $this->createNode($child);
            $descendantIds = [(int) $child->getId(), (int) $grandChild->getId()];

            $this->join($parent, $realm);
            self::assertEqualsCanonicalizing($descendantIds, $reported->getArrayCopy(), 'ROOT join on a saved subtree not reported.');
            self::assertEmpty(array_diff([...$descendantIds, (int) $parent->getId()], $bus->nodeIds), 'Descendants joining a realm in bulk not reindexed.');

            foreach ([$child, $grandChild] as $node) {
                $this->em()->remove($this->realmNode($node, $realm) ?? throw new \LogicException());
            }
            $stale = $this->createNode();
            $this->em()->persist((new RealmNode())->setNode($stale)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_AUTO));
            $this->em()->flush();
            $reported->exchangeArray([]);
            $bus->nodeIds = [];
            $container->get(RealmNodeInheritance::class)->rebuild(prune: true);
            $expected = [...$descendantIds, (int) $stale->getId()];
            self::assertEqualsCanonicalizing($expected, array_values(array_intersect($reported->getArrayCopy(), $expected)), 'Rebuild not reported.');
            self::assertEmpty(array_diff($expected, $bus->nodeIds), 'Realm nodes rebuilt or pruned in bulk not reindexed.');
        } finally {
            $dispatcher->removeListener(RealmNodesBulkWrittenEvent::class, $listener);
        }
    }

    public function testRebuildCommandWritesMissingRealmNodes(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $page = $this->createNode();
        $block = $this->createNode($page, 'BasicBlock');
        $this->join($parent, $realm);
        $this->join($page, $realm, RealmInterface::INHERITANCE_NONE);
        foreach ([$child, $block] as $node) {
            $this->em()->remove($this->realmNode($node, $realm) ?? throw new \LogicException());
        }
        $this->em()->flush();

        $tester = new CommandTester((new Application(static::$kernel))->find('realms:inheritance:rebuild'));
        $tester->execute(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($realm->getName(), $tester->getDisplay());
        self::assertNull($this->realmNode($child, $realm), 'Dry-run writes nothing.');
        self::assertNull($this->realmNode($block, $realm), 'Dry-run writes nothing.');

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($block, $realm, RealmInterface::INHERITANCE_AUTO);

        $tester->execute(['--dry-run' => true]);
        self::assertStringNotContainsString($realm->getName(), $tester->getDisplay(), 'Rebuild is idempotent.');
    }

    public function testRebuildCommandPrunesAutoRealmNodesNoLongerInherited(): void
    {
        $realm = $this->createRealm();
        $parent = $this->createNode();
        $child = $this->createNode($parent);
        $this->join($parent, $realm);
        $stale = $this->createNode();
        $this->join($stale, $realm, RealmInterface::INHERITANCE_AUTO);
        $tester = new CommandTester((new Application(static::$kernel))->find('realms:inheritance:rebuild'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->assertRealmNode($stale, $realm, RealmInterface::INHERITANCE_AUTO);

        $tester->execute(['--prune' => true, '--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($realm->getName(), $tester->getDisplay());
        $this->assertRealmNode($stale, $realm, RealmInterface::INHERITANCE_AUTO);

        $tester->execute(['--prune' => true]);
        $tester->assertCommandIsSuccessful();
        $this->em()->clear();
        self::assertNull($this->realmNode($stale, $realm), 'An AUTO realm node no longer inherited is removed.');
        $this->assertRealmNode($child, $realm, RealmInterface::INHERITANCE_AUTO);
        $this->assertRealmNode($parent, $realm, RealmInterface::INHERITANCE_ROOT);
    }

    /**
     * As RealmNodeController::defaultAction does: the event is dispatched before the flush.
     */
    private function join(Node $node, Realm $realm, string $inheritanceType = RealmInterface::INHERITANCE_ROOT): RealmNode
    {
        $realmNode = (new RealmNode())->setNode($node)->setRealm($realm)->setInheritanceType($inheritanceType);
        $this->em()->persist($realmNode);
        $this->dispatch(new NodeJoinedRealmEvent($realmNode));
        $this->em()->flush();

        return $realmNode;
    }

    /**
     * As RealmNodeController::deleteAction does, then a worker handles the Clean message.
     */
    private function leaveAndClean(RealmNode $realmNode): void
    {
        // The async transport is not handled in tests: the Clean message is captured as the subscriber builds it.
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->messages[] = $envelope->getMessage();

                return $envelope;
            }
        };
        (new RealmNodeInheritanceSubscriber($bus))->onNodeLeftRealm(new NodeLeftRealmEvent($realmNode));
        $this->em()->remove($realmNode);
        $this->dispatch(new NodeLeftRealmEvent($realmNode));
        $this->em()->flush();
        $handler = static::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class);
        foreach ($bus->messages as $message) {
            if ($message instanceof CleanRealmNodeInheritanceMessage) {
                $handler($message);
            }
        }
    }

    private function dispatch(object $event): void
    {
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
    }

    private function assertRealmNode(Node $node, Realm $realm, string $inheritanceType): void
    {
        $realmNode = $this->realmNode($node, $realm);
        self::assertNotNull($realmNode, sprintf('Node %s has no realm node.', $node->getId()));
        self::assertSame($inheritanceType, $realmNode->getInheritanceType());
    }

    private function realmNode(Node $node, Realm $realm): ?RealmNode
    {
        return $this->em()->getRepository(RealmNode::class)->findOneBy(['node' => $node->getId(), 'realm' => $realm->getId()]);
    }

    private function createRealm(string $behaviour = RealmInterface::BEHAVIOUR_DENY): Realm
    {
        $realm = new Realm();
        $realm->setName('inheritance-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour($behaviour);
        $realm->setRoleEntity($this->realmRole('ROLE_NEVER_GRANTED_TO_ANONYMOUS'));
        $this->em()->persist($realm);
        $this->em()->flush();
        array_unshift($this->created, [Realm::class, (int) $realm->getId()]);

        return $realm;
    }

    /**
     * A published node, created as NodeController::addChildAction does.
     */
    private function createNode(?Node $parent = null, string $nodeTypeName = 'Page'): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent);
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setStatus(Node::PUBLISHED);
        $this->em()->flush();
        $node = $source->getNode();
        $this->created[] = [Node::class, (int) $node->getId()];
        $this->dispatch(new NodeCreatedEvent($node));

        return $node;
    }

    private function generate(Node $parent): NodesSources
    {
        $container = static::getContainer();

        // UniqueNodeGenerator flushes: built here as it does, without flushing.
        $nodeType = $container->get(NodeTypes::class)->get('Page') ?? throw new \LogicException();
        $node = (new Node())->setNodeType($nodeType)->setNodeName('unflushed-' . uniqid());
        $parent->addChild($node);
        /** @var class-string<NodesSources> $sourceClass */
        $sourceClass = NodeType::getGeneratedEntitiesNamespace() . '\\' . $nodeType->getSourceEntityClassName();
        $source = new $sourceClass($node, $container->get(TranslationRepository::class)->findDefault() ?? throw new \LogicException());
        $source->setTitle($node->getNodeName());
        $this->em()->persist($node);
        $this->em()->persist($source);

        return $source;
    }

    /**
     * A node without source, persisted but not flushed.
     */
    private function bareNode(string $name, Node $parent, string $nodeTypeName = 'Page'): Node
    {
        $node = (new Node())->setNodeType(static::getContainer()->get(NodeTypes::class)->get($nodeTypeName) ?? throw new \LogicException())->setNodeName($name)->setParent($parent);
        $this->em()->persist($node);

        return $node;
    }

    private function realmRole(string $name): Role
    {
        $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
        if (null === $role) {
            $role = new Role($name);
            $this->em()->persist($role);
            $this->em()->flush();
        }

        return $role;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
