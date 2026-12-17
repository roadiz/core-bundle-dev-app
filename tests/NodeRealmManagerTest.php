<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\Message\ApplyRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\ApplyRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Message\Handler\CleanRealmNodeInheritanceMessageHandler;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeRealmManager;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeRealmManager votes EDIT_REALMS on the node for an explicit actor, checks without any effect, refuses a realm
 * the node already joined, dispatches NodeJoinedRealmEvent after the flush and NodeLeftRealmEvent before it, inside
 * the transaction, and sends the realm inheritance messages only after the commit. The back-office node realms
 * page goes through it.
 */
final class NodeRealmManagerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_REALM_NODES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nrm-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null === $entity) {
                continue;
            }
            if ($entity instanceof Node) {
                foreach ($entity->getChildren() as $child) {
                    $em->remove($child);
                }
            }
            $em->remove($entity);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $node = $this->createNode('check');
        $realm = $this->createRealm('a');
        $realmNode = $this->createRealmNode($node, $this->createRealm('b'));
        $events = self::collectEvents(NodeJoinedRealmEvent::class);
        $left = self::collectEvents(NodeLeftRealmEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);

        $check = $this->manager()->checkJoin($actor, $node, $realm);
        self::assertTrue($check->isValid());
        self::assertSame(
            [sprintf('nodes/%s/realms/%s', $node->getId(), $realm->getId()) => ['from' => null, 'to' => RealmInterface::INHERITANCE_ROOT]],
            $check->changes
        );
        self::assertSame(
            [sprintf('nodes/%s/realms/%s', $node->getId(), $realmNode->getRealm()->getId()) => ['from' => RealmInterface::INHERITANCE_ROOT, 'to' => null]],
            $this->manager()->checkLeave($actor, $realmNode)->changes
        );
        foreach ([
            fn () => $this->manager()->join($actor, $node, $realm),
            fn () => $this->manager()->leave($actor, $realmNode),
        ] as $write) {
            try {
                $write();
                self::fail('A read-only actor must not change node realms.');
            } catch (ReadOnlyActorException) {
            }
        }

        self::assertCount(0, $events);
        self::assertCount(0, $left);
        self::assertCount(1, $this->realmNodes($node));
        self::assertSame([], self::inheritanceMessages(ApplyRealmNodeInheritanceMessage::class));
        self::assertSame([], self::inheritanceMessages(CleanRealmNodeInheritanceMessage::class));
    }

    public function testNodeIsVoted(): void
    {
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);
        $realm = $this->createRealm('a');
        $chrooted = $this->actor(self::ROLES, chroot: $chroot);
        $chrootRealmNode = $this->createRealmNode($chroot, $this->createRealm('b'));

        foreach ([
            'no realm nodes role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_REALMS']), $inside],
            'chroot itself' => [$chrooted, $chroot],
        ] as $label => [$actor, $node]) {
            try {
                $this->manager()->checkJoin($actor, $node, $realm);
                self::fail($label.': joining must be denied.');
            } catch (AccessDeniedException) {
            }
        }
        try {
            $this->manager()->checkLeave($chrooted, $chrootRealmNode);
            self::fail('Leaving a realm on the chroot itself must be denied.');
        } catch (AccessDeniedException) {
        }

        self::assertTrue($this->manager()->checkJoin($chrooted, $inside, $realm)->isValid());
    }

    public function testJoiningTwiceOrWithUnknownInheritanceIsAViolation(): void
    {
        $node = $this->createNode('twice');
        $realm = $this->createRealm('a');
        $this->createRealmNode($node, $realm);

        self::assertFalse($this->manager()->checkJoin(Actor::system(), $node, $realm)->isValid());
        self::assertFalse($this->manager()->checkJoin(Actor::system(), $node, $this->createRealm('b'), 'everywhere')->isValid());
        try {
            $this->manager()->join(Actor::system(), $node, $realm, RealmInterface::INHERITANCE_AUTO);
            self::fail('A node must not join a realm twice.');
        } catch (ValidationFailedException) {
        }
        self::assertCount(1, $this->realmNodes($node));
    }

    public function testJoiningWithAutoInheritanceIsAViolation(): void
    {
        $node = $this->createNode('auto');
        $realm = $this->createRealm('a');

        $check = $this->manager()->checkJoin(Actor::system(), $node, $realm, RealmInterface::INHERITANCE_AUTO);
        self::assertFalse($check->isValid());
        self::assertSame('inheritanceType', $check->violations->get(0)->getPropertyPath());
        try {
            $this->manager()->join(Actor::system(), $node, $realm, RealmInterface::INHERITANCE_AUTO);
            self::fail('AUTO realm nodes are written by Roadiz only.');
        } catch (ValidationFailedException) {
        }
        self::assertCount(0, $this->realmNodes($node));
        self::assertTrue($this->manager()->checkJoin(Actor::system(), $node, $realm, RealmInterface::INHERITANCE_NONE)->isValid());
    }

    public function testBackofficeRealmsFormDoesNotOfferAutoInheritance(): void
    {
        $node = $this->createNode('form-auto');
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/realms/'.$node->getId());
        self::assertResponseIsSuccessful();
        $choices = $crawler->filter('select[name="realm_node[inheritanceType]"] option')->each(
            fn ($option) => $option->attr('value')
        );
        self::assertSame([RealmInterface::INHERITANCE_ROOT, RealmInterface::INHERITANCE_NONE], $choices);
    }

    public function testJoinDispatchesAfterFlushAndSendsInheritanceAfterCommit(): void
    {
        $node = $this->createNode('join');
        $realm = $this->createRealm('a');
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeJoinedRealmEvent::class,
            function (NodeJoinedRealmEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    null !== $event->getRealmNode()->getId(),
                    \count(self::inheritanceMessages(ApplyRealmNodeInheritanceMessage::class)),
                ];
            }
        );

        $realmNode = $this->manager()->join(Actor::system(), $node, $realm);

        self::assertSame([[true, true, 0]], $seen);
        self::assertSame(RealmInterface::INHERITANCE_ROOT, $realmNode->getInheritanceType());
        $messages = self::inheritanceMessages(ApplyRealmNodeInheritanceMessage::class);
        self::assertCount(1, $messages);
        self::assertSame([$node->getId(), $realm->getId()], [$messages[0]->getNodeId(), $messages[0]->getRealmId()]);
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($node->getNodeName()));
    }

    public function testFailedJoinSendsNothing(): void
    {
        $node = $this->createNode('failed');
        $realm = $this->createRealm('a');
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeJoinedRealmEvent::class,
            function (): void {
                throw new \RuntimeException('Listener failure.');
            }
        );

        try {
            $this->manager()->join(Actor::system(), $node, $realm);
            self::fail('The listener failure must abort the join.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failure.', $exception->getMessage());
        }

        static::getContainer()->get('doctrine')->resetManager();
        self::assertCount(0, $this->realmNodes($node));
        self::assertSame([], self::inheritanceMessages(ApplyRealmNodeInheritanceMessage::class));
    }

    public function testLeaveDispatchesBeforeFlushWhileTheRealmNodeHasItsId(): void
    {
        $node = $this->createNode('leave');
        $realm = $this->createRealm('a');
        $realmNode = $this->createRealmNode($node, $realm);
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeLeftRealmEvent::class,
            function (NodeLeftRealmEvent $event) use ($connection, &$seen): void {
                $id = $event->getRealmNode()->getId();
                $seen[] = [
                    $connection->isTransactionActive(),
                    null !== $id && false !== $connection->fetchOne('SELECT id FROM realms_nodes WHERE id = ?', [$id]),
                    \count(self::inheritanceMessages(CleanRealmNodeInheritanceMessage::class)),
                ];
            }
        );

        $this->manager()->leave(Actor::system(), $realmNode);

        self::assertSame([[true, true, 0]], $seen);
        self::assertCount(0, $this->realmNodes($node));
        self::assertCount(1, self::inheritanceMessages(CleanRealmNodeInheritanceMessage::class));
    }

    public function testCleanHandledAfterRootRejoinKeepsTheRealm(): void
    {
        $parent = $this->createNode('rejoin');
        $child = $this->createNode('rejoin-child', $parent);
        $realm = $this->createRealm('a');
        $apply = static::getContainer()->get(ApplyRealmNodeInheritanceMessageHandler::class);
        $clean = static::getContainer()->get(CleanRealmNodeInheritanceMessageHandler::class);

        $realmNode = $this->manager()->join(Actor::system(), $parent, $realm);
        $this->manager()->leave(Actor::system(), $realmNode);
        $this->manager()->join(Actor::system(), $parent, $realm);
        // Workers handle the rejoin before the leave clean-up.
        $apply(new ApplyRealmNodeInheritanceMessage($parent->getId(), $realm->getId()));
        $clean(new CleanRealmNodeInheritanceMessage($parent->getId(), $realm->getId()));

        $parentRealmNodes = $this->realmNodes($parent);
        self::assertCount(1, $parentRealmNodes);
        self::assertSame(RealmInterface::INHERITANCE_ROOT, $parentRealmNodes[0]->getInheritanceType());
        $childRealmNodes = $this->realmNodes($child);
        self::assertCount(1, $childRealmNodes);
        self::assertSame(RealmInterface::INHERITANCE_AUTO, $childRealmNodes[0]->getInheritanceType());
    }

    public function testBackofficeRealmsPageGoesThroughManager(): void
    {
        $node = $this->createNode('form');
        $realm = $this->createRealm('a');
        $joined = self::collectEvents(NodeJoinedRealmEvent::class);
        $left = self::collectEvents(NodeLeftRealmEvent::class);
        $this->login(self::ROLES);
        $url = '/rz-admin/nodes/realms/'.$node->getId();

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="realm_node"]')->form([
            'realm_node[realm]' => (string) $realm->getId(),
            'realm_node[inheritanceType]' => RealmInterface::INHERITANCE_NONE,
        ]));
        self::assertResponseRedirects($url);
        self::assertCount(1, $joined);
        $realmNodes = $this->realmNodes($node);
        self::assertCount(1, $realmNodes);
        self::assertSame(RealmInterface::INHERITANCE_NONE, $realmNodes[0]->getInheritanceType());

        $crawler = $this->client->request('GET', $url.'/delete/'.$realmNodes[0]->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects($url);
        self::assertCount(1, $left);
        self::assertCount(0, $this->realmNodes($node));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private static function inheritanceMessages(string $class): array
    {
        return array_values(array_filter(self::sentMessages(), fn (object $message) => $message instanceof $class));
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false, ?Node $chroot = null): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function createRealm(string $suffix): Realm
    {
        $realm = new Realm();
        $realm->setName($this->prefix.'-'.$suffix);
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole('ROLE_NODE_REALM_MANAGER_TEST');
        $this->em()->persist($realm);
        $this->em()->flush();
        // Removed after the nodes, whose realm nodes cascade.
        array_unshift($this->created, [Realm::class, (int) $realm->getId()]);

        return $realm;
    }

    private function createRealmNode(Node $node, Realm $realm): RealmNode
    {
        $realmNode = (new RealmNode())
            ->setNode($node)
            ->setRealm($realm)
            ->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->em()->persist($realmNode);
        $this->em()->flush();

        return $realmNode;
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $node = static::getContainer()->get(NodeCreator::class)
            ->create(Actor::system(), new NodeCreationInput($nodeType, $translation, $parent, $this->prefix.' '.$suffix))
            ->getNode();
        $node->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $node->getId()];
        }

        return $node;
    }

    /**
     * @return list<RealmNode>
     */
    private function realmNodes(Node $node): array
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return static::getContainer()->get(RealmNodeRepository::class)->findByNode($reloaded);
    }

    private function manager(): NodeRealmManager
    {
        return static::getContainer()->get(NodeRealmManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
