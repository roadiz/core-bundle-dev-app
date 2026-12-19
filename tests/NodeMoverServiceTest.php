<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Node\NodePathChangedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeMover;
use RZ\Roadiz\CoreBundle\Node\NodeMoverService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeMoverService votes MOVE on the node and CREATE on the new parent for an explicit actor, checks without
 * any effect, refuses locked nodes, cycles and foreign siblings, and dispatches its events after the flush,
 * inside the transaction.
 */
final class NodeMoverServiceTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array MOVE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'];
    private const array MOVE_ONLY_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_MOVE'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nms-'.substr(md5(uniqid('', true)), 0, 10);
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
            if ($entity instanceof Node) {
                $entity->setParent(null);
            }
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCheckHasNoEffect(): void
    {
        $node = $this->createNode('check');
        $target = $this->createNode('check-target');
        $sibling = $this->createNode('check-sibling', $target);
        $updated = self::collectEvents(NodeUpdatedEvent::class);

        $result = $this->service()->check(
            $this->actor(self::MOVE_ROLES, readOnly: true),
            $node,
            new LeafMoveInput($target, before: $sibling),
        );

        self::assertTrue($result->isValid());
        self::assertSame([
            sprintf('nodes/%s/parent', $node->getId()) => ['from' => null, 'to' => $target->getId()],
            sprintf('nodes/%s/position', $node->getId()) => ['from' => $node->getPosition(), 'to' => $sibling->getPosition() - 0.5],
        ], $result->changes);
        self::assertCount(0, $updated);
        self::assertNull($this->reload($node)->getParent());
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $node = $this->createNode('read-only');
        $target = $this->createNode('read-only-target');
        $actor = $this->actor(self::MOVE_ROLES, readOnly: true);

        $this->service()->check($actor, $node, new LeafMoveInput($target));
        try {
            $this->service()->move($actor, $node, new LeafMoveInput($target));
            self::fail('A read-only actor must not move a node.');
        } catch (ReadOnlyActorException) {
        }
        self::assertNull($this->reload($node)->getParent());
    }

    public function testActorMustBeGrantedOnNodeAndNewParent(): void
    {
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);
        $outside = $this->createNode('outside');

        foreach ([
            'no setting role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), $chroot],
            'parent outside chroot' => [$this->actor(self::MOVE_ROLES, chroot: $chroot), $outside],
            'root from chroot' => [$this->actor(self::MOVE_ROLES, chroot: $chroot), null],
        ] as $label => [$actor, $parent]) {
            try {
                $this->service()->check($actor, $inside, new LeafMoveInput($parent));
                self::fail($label.': the move must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        $this->service()->move(Actor::system(), $inside, new LeafMoveInput($outside));
        self::assertSame($outside->getId(), $this->reload($inside)->getParent()?->getId());
    }

    /**
     * ROLE_ACCESS_NODES_MOVE grants moving without the node settings: transtyping and settings stay denied,
     * CREATE on the new parent and the user chroot still apply.
     */
    public function testMoveRoleMovesWithoutSettings(): void
    {
        $chroot = $this->createNode('move-chroot');
        $node = $this->createNode('move-node', $chroot);
        $target = $this->createNode('move-target', $chroot);
        $outside = $this->createNode('move-outside');
        $actor = $this->actor(self::MOVE_ONLY_ROLES);
        $checker = static::getContainer()->get(ActorAuthorizationChecker::class);

        self::assertTrue($checker->isGranted($actor, NodeVoter::MOVE, $node));
        self::assertFalse($checker->isGranted($actor, NodeVoter::EDIT_SETTING, $node));
        self::assertFalse($checker->isGranted($actor, NodeVoter::TRANSTYPE, $node));

        foreach ([
            'move role without nodes role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES_MOVE']), $target],
            'parent outside chroot' => [$this->actor(self::MOVE_ONLY_ROLES, chroot: $chroot), $outside],
            'chroot itself' => [$this->actor(self::MOVE_ONLY_ROLES, chroot: $node), $target],
        ] as $label => [$denied, $parent]) {
            try {
                $this->service()->check($denied, $node, new LeafMoveInput($parent));
                self::fail($label.': the move must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        $this->service()->move($this->actor(self::MOVE_ONLY_ROLES, chroot: $chroot), $node, new LeafMoveInput($target));
        self::assertSame($target->getId(), $this->reload($node)->getParent()?->getId());
    }

    public function testRefusedMovesWriteNothing(): void
    {
        $top = $this->createNode('top');
        $child = $this->createNode('child', $top);
        $other = $this->createNode('other');
        $foreign = $this->createNode('foreign', $other);
        $locked = $this->createNode('locked');
        $locked->setLocked(true);
        $this->em()->flush();
        $actor = $this->actor(self::MOVE_ROLES);

        foreach ([
            'cycle' => [$top, new LeafMoveInput($child)],
            'itself' => [$top, new LeafMoveInput($top)],
            'locked' => [$locked, new LeafMoveInput($other)],
            'foreign sibling' => [$child, new LeafMoveInput($top, after: $foreign)],
            'tag as sibling' => [$child, new LeafMoveInput($top, before: new Tag())],
        ] as $label => [$node, $input]) {
            self::assertFalse($this->service()->check($actor, $node, $input)->isValid(), $label);
            try {
                $this->service()->move($actor, $node, $input);
                self::fail($label.': the move must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        self::assertNull($this->reload($top)->getParent());
        self::assertNull($this->reload($locked)->getParent());
        self::assertSame($top->getId(), $this->reload($child)->getParent()?->getId());
    }

    public function testMoveDispatchesEventsAfterFlushInsideTransaction(): void
    {
        $node = $this->createNode('moved');
        $target = $this->createNode('target');
        $first = $this->createNode('first', $target);
        $second = $this->createNode('second', $target);
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeUpdatedEvent::class,
            function (NodeUpdatedEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT parent_node_id FROM nodes WHERE id = ?', [$event->getNode()->getId()]),
                ];
            }
        );
        $paths = self::collectEvents(NodePathChangedEvent::class);
        $sources = self::collectEvents(NodesSourcesUpdatedEvent::class);

        $this->service()->move($this->actor(self::MOVE_ROLES), $node, new LeafMoveInput($target, after: $first));

        self::assertSame([[true, $target->getId()]], $seen);
        self::assertCount(1, $paths);
        self::assertCount(1, $sources);
        self::assertSame(
            [$first->getId(), $node->getId(), $second->getId()],
            array_map(fn (Node $child) => $child->getId(), $this->reload($target)->getChildren()->toArray()),
        );
    }

    /**
     * moveAndReport() returns the paths NodePathChangedEvent carried; NodeRedirectionSubscriber redirects them only
     * in prod, so the redirection is created here as it does.
     */
    public function testMoveReportsPreviousPathsOfRedirections(): void
    {
        $node = $this->createNode('paths');
        $target = $this->createNode('paths-target');
        $paths = self::collectEvents(NodePathChangedEvent::class);

        $result = $this->service()->moveAndReport($this->actor(self::MOVE_ROLES), $node, new LeafMoveInput($target));

        self::assertSame($node, $result->node);
        self::assertCount(1, $paths);
        self::assertSame($paths[0]->getPaths(), $result->previousPaths);
        $previous = array_values($result->previousPaths);
        self::assertCount(1, $previous);
        self::assertStringEndsWith('/'.$this->prefix.'-paths', $previous[0]);

        static::getContainer()->get(NodeMover::class)->redirectAll($node, $result->previousPaths);
        $this->em()->flush();
        $repository = static::getContainer()->get(RedirectionRepository::class);
        $redirections = $repository->findByQueries([...$previous, '/not-a-redirection']);
        self::assertSame([$previous[0]], array_map(fn (Redirection $redirection) => $redirection->getQuery(), $redirections));
        self::assertSame($node->getNodeSources()->first(), $redirections[0]->getRedirectNodeSource());
        self::assertSame([], $repository->findByQueries([]));
    }

    public function testBackofficeMovesBeforeNextSibling(): void
    {
        $node = $this->createNode('backoffice');
        $target = $this->createNode('backoffice-target');
        $first = $this->createNode('backoffice-first', $target);
        $this->login(self::MOVE_ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
            'csrfToken' => $this->ajaxToken(),
            'id' => $node->getId(),
            'newParentId' => $target->getId(),
            'nextId' => $first->getId(),
        ]);

        self::assertResponseStatusCodeSame(206);
        self::assertSame(
            [$node->getId(), $first->getId()],
            array_map(fn (Node $child) => $child->getId(), $this->reload($target)->getChildren()->toArray()),
        );
    }

    public function testBackofficeRefusesLockedNode(): void
    {
        $node = $this->createNode('backoffice-locked');
        $node->setLocked(true);
        $this->em()->flush();
        $target = $this->createNode('backoffice-locked-target');
        $this->login(self::MOVE_ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/position', [
            'csrfToken' => $this->ajaxToken(),
            'id' => $node->getId(),
            'newParentId' => $target->getId(),
        ]);

        self::assertResponseStatusCodeSame(400);
        self::assertNull($this->reload($node)->getParent());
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

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        if (null !== $parent) {
            $parent = $this->em()->find(Node::class, $parent->getId());
        }
        $node = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        )->getNode();
        $node->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function service(): NodeMoverService
    {
        return static::getContainer()->get(NodeMoverService::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
