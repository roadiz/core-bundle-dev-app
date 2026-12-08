<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\ArticleController;
use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDuplicatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeDuplicatorService votes DUPLICATE on the source and CREATE on the copy parent for an explicit actor,
 * checks without any effect, and dispatches NodeCreatedEvent then NodeDuplicatedEvent after the flush,
 * inside the transaction.
 */
final class NodeDuplicatorActorTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nda-'.substr(md5(uniqid('', true)), 0, 10);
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
            // Copies are not tracked: remove them with their parent.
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
        $parent = $this->createNode('check-parent');
        $source = $this->createNode('check', $parent);
        $events = self::collectEvents(NodeCreatedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);

        self::assertTrue($this->service()->check($actor, $source)->isValid());
        try {
            $this->service()->duplicate($actor, $source);
            self::fail('A read-only actor must not duplicate a node.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount(0, $events);
        self::assertCount(1, $this->reload($parent)->getChildren());
    }

    public function testActorMustBeGrantedOnSourceAndCopyParent(): void
    {
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);
        $outside = $this->createNode('outside');

        foreach ([
            'no nodes role' => [$this->actor(['ROLE_BACKEND_USER']), $inside, null],
            'chroot itself' => [$this->actor(self::ROLES, chroot: $chroot), $chroot, null],
            'parent outside chroot' => [$this->actor(self::ROLES, chroot: $chroot), $inside, new LeafMoveInput($outside)],
            'root from chroot' => [$this->actor(self::ROLES, chroot: $chroot), $inside, new LeafMoveInput()],
        ] as $label => [$actor, $source, $placement]) {
            try {
                $this->service()->check($actor, $source, $placement);
                self::fail($label.': the duplication must be denied.');
            } catch (AccessDeniedException) {
            }
        }
    }

    public function testRefusedDuplicationsCreateNothing(): void
    {
        $parent = $this->createNode('refused-parent');
        $locked = $this->createNode('locked', $parent);
        $locked->setLocked(true);
        $other = $this->createNode('other');
        $foreign = $this->createNode('foreign', $other);
        $source = $this->createNode('source', $parent);
        $this->em()->flush();
        $actor = $this->actor(self::ROLES);

        foreach ([
            'locked' => [$locked, null],
            'foreign sibling' => [$source, new LeafMoveInput($parent, after: $foreign)],
        ] as $label => [$node, $placement]) {
            self::assertFalse($this->service()->check($actor, $node, $placement)->isValid(), $label);
            try {
                $this->service()->duplicate($actor, $node, $placement);
                self::fail($label.': the duplication must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        self::assertCount(2, $this->reload($parent)->getChildren());
        self::assertCount(1, $this->reload($other)->getChildren());
    }

    public function testDuplicateDispatchesEventsAfterFlushInsideTransaction(): void
    {
        $parent = $this->createNode('events-parent');
        $source = $this->createNode('events', $parent);
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        foreach ([NodeCreatedEvent::class, NodeDuplicatedEvent::class] as $eventClass) {
            $dispatcher->addListener($eventClass, function (NodeCreatedEvent|NodeDuplicatedEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $event::class,
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT parent_node_id FROM nodes WHERE id = ?', [$event->getNode()->getId()]),
                ];
            });
        }

        $copy = $this->service()->duplicate($this->actor(self::ROLES), $source);

        self::assertNotSame($source->getId(), $copy->getId());
        self::assertTrue($copy->getStatus()->isDraft());
        self::assertSame([
            [NodeCreatedEvent::class, true, $parent->getId()],
            [NodeDuplicatedEvent::class, true, $parent->getId()],
        ], $seen);
    }

    public function testDuplicateAtPlacementAfterSibling(): void
    {
        $source = $this->createNode('placed');
        $target = $this->createNode('placed-target');
        $first = $this->createNode('placed-first', $target);
        $second = $this->createNode('placed-second', $target);

        $copy = $this->service()->duplicate(Actor::system(), $source, new LeafMoveInput($target, after: $first));

        self::assertSame(
            [$first->getId(), $copy->getId(), $second->getId()],
            array_map(fn (Node $child) => $child->getId(), $this->reload($target)->getChildren()->toArray()),
        );
    }

    public function testBackofficePasteAfterPreviousNode(): void
    {
        $source = $this->createNode('paste');
        $target = $this->createNode('paste-target');
        $previous = $this->createNode('paste-previous', $target);
        $this->login(self::ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/paste', [
            'csrfToken' => $this->ajaxToken(),
            'nodeId' => $source->getId(),
            'prevNodeId' => $previous->getId(),
        ]);

        self::assertResponseStatusCodeSame(206);
        $children = $this->reload($target)->getChildren()->toArray();
        self::assertCount(2, $children);
        self::assertSame($previous->getId(), $children[0]->getId());
        self::assertTrue($children[1]->getStatus()->isDraft());
    }

    public function testBackofficeDuplicateRefusesLockedNode(): void
    {
        $parent = $this->createNode('ajax-locked-parent');
        $locked = $this->createNode('ajax-locked', $parent);
        $locked->setLocked(true);
        $this->em()->flush();
        $this->login(self::ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/duplicate', [
            'csrfToken' => $this->ajaxToken(),
            'nodeId' => $locked->getId(),
        ]);

        self::assertResponseStatusCodeSame(400);
        self::assertCount(1, $this->reload($parent)->getChildren());
    }

    /**
     * Project controllers extending AbstractSingleNodeTypeController duplicate templates for the current user,
     * without renumbering the siblings of the copy (large shadow containers).
     */
    public function testCreateFromDuplicationVotesForCurrentUser(): void
    {
        $parent = $this->createNode('template-parent');
        $before = $this->createNode('template-before', $parent);
        $template = $this->createNode('template', $parent);
        $after = $this->createNode('template-after', $parent);
        $connection = $this->em()->getConnection();
        foreach ([$before, $template, $after] as $i => $node) {
            $connection->executeStatement(
                'UPDATE nodes SET position = ?, updated_at = ? WHERE id = ?',
                [$i + 1, '2001-01-01 00:00:00', $node->getId()],
            );
        }
        $siblings = fn (): array => $connection->fetchAllNumeric(
            'SELECT id, position, updated_at FROM nodes WHERE id IN (?, ?) ORDER BY id',
            [$before->getId(), $after->getId()],
        );
        $unchanged = $siblings();
        $this->em()->clear();
        $template = $this->em()->find(Node::class, $template->getId()) ?? throw new \LogicException('No template.');

        $controller = static::getContainer()->get(ArticleController::class);
        $createFromDuplication = \Closure::bind(
            fn (NodesSources $source): NodesSources => $this->createFromDuplication($source),
            $controller,
            ArticleController::class,
        );
        $tokenStorage = static::getContainer()->get('security.token_storage');
        $source = $template->getNodeSources()->first() ?: throw new \LogicException('No source.');

        $tokenStorage->setToken($this->actor(['ROLE_BACKEND_USER'])->token);
        try {
            $createFromDuplication($source);
            self::fail('Duplicating a template needs DUPLICATE and CREATE.');
        } catch (AccessDeniedException) {
        }

        $tokenStorage->setToken($this->actor(self::ROLES)->token);
        $copy = $createFromDuplication($source);
        self::assertNotSame($template->getId(), $copy->getNode()->getId());
        self::assertEquals(2.0, $copy->getNode()->getPosition());
        self::assertSame($unchanged, $siblings());
        self::assertCount(4, $this->reload($parent)->getChildren());

        // Other entry points still renumber the siblings.
        $this->service()->duplicate(Actor::system(), $this->reload($template));
        self::assertNotSame($unchanged, $siblings());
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

    private function service(): NodeDuplicatorService
    {
        return static::getContainer()->get(NodeDuplicatorService::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
