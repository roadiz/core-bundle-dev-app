<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUndeletedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeStatusTransitioner votes every node it touches for an explicit actor, checks without any effect,
 * and dispatches deletion events after the flush, inside the transaction.
 */
final class NodeStatusTransitionerTest extends KernelTestCase
{
    use EffectsCollectorTrait;

    private const array ADMIN_ROLES = ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'];

    private string $prefix;

    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'nst-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $registry = static::getContainer()->get('doctrine');
        if (!$this->em()->isOpen()) {
            $registry->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * check() votes and plans, but writes nothing: database, Gedmo versions and messages are unchanged.
     */
    public function testCheckHasNoEffect(): void
    {
        $parent = $this->createNode('check', NodeStatus::DRAFT);
        $child = $this->createNode('check-child', NodeStatus::DRAFT, $parent);
        $source = $child->getNodeSources()->first() ?: throw new \LogicException('No source.');
        $source->setUnpublishedAt(new \DateTime('-1 day'));
        $this->em()->flush();
        $versions = $this->versionCount();
        $messages = \count(self::sentMessages());

        $result = $this->transitioner()->check($this->actor(self::ADMIN_ROLES, readOnly: true), $parent, 'publish', true);

        self::assertTrue($result->isValid());
        self::assertSame([
            sprintf('nodes/%s/status', $parent->getId()) => ['from' => 'DRAFT', 'to' => 'PUBLISHED'],
            sprintf('nodes/%s/status', $child->getId()) => ['from' => 'DRAFT', 'to' => 'PUBLISHED'],
        ], $result->changes);
        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('unpublication date', $result->warnings[0]);

        self::assertTrue($parent->getStatus()->isDraft());
        self::assertSame($versions, $this->versionCount());
        self::assertCount($messages, self::sentMessages());
        $this->em()->clear();
        self::assertTrue($this->reload($parent)->getStatus()->isDraft());
        self::assertTrue($this->reload($child)->getStatus()->isDraft());
    }

    public function testCheckReportsDisabledTransitionAsViolation(): void
    {
        $node = $this->createNode('disabled', NodeStatus::DRAFT);

        $result = $this->transitioner()->check($this->actor(self::ADMIN_ROLES), $node, 'archive');

        self::assertFalse($result->isValid());
        self::assertSame([], $result->changes);

        try {
            $this->transitioner()->apply($this->actor(self::ADMIN_ROLES), $node, 'archive');
            self::fail('A disabled transition must not be applied.');
        } catch (ValidationFailedException) {
        }
        self::assertTrue($this->reload($node)->getStatus()->isDraft());
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $node = $this->createNode('read-only', NodeStatus::DRAFT);
        $actor = $this->actor(self::ADMIN_ROLES, readOnly: true);

        self::assertTrue($this->transitioner()->check($actor, $node, 'publish')->isValid());
        foreach ([
            fn () => $this->transitioner()->apply($actor, $node, 'publish'),
            fn () => $this->transitioner()->applyMany($actor, [$node], 'publish'),
        ] as $call) {
            try {
                $call();
                self::fail('A read-only actor must not apply a transition.');
            } catch (ReadOnlyActorException) {
            }
        }
        self::assertTrue($this->reload($node)->getStatus()->isDraft());
    }

    public function testDeniedActorChangesNothing(): void
    {
        $node = $this->createNode('denied', NodeStatus::DRAFT);
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);

        foreach ([
            fn () => $this->transitioner()->check($actor, $node, 'publish'),
            fn () => $this->transitioner()->applyMany($actor, [$node], 'publish'),
        ] as $call) {
            try {
                $call();
                self::fail('An actor without the status right must be denied.');
            } catch (AccessDeniedException) {
            }
        }
        self::assertTrue($this->reload($node)->getStatus()->isDraft());
    }

    /**
     * NodeDeletedEvent is dispatched once per given node, after the flush and before the commit.
     */
    public function testDeletionEventIsDispatchedOncePerRootAfterFlushInTransaction(): void
    {
        $parent = $this->createNode('delete', NodeStatus::PUBLISHED);
        $child = $this->createNode('delete-child', NodeStatus::DRAFT, $parent);
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeDeletedEvent::class,
            function (NodeDeletedEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $event->getNode()->getId(),
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT status FROM nodes WHERE id = ?', [$event->getNode()->getId()]),
                ];
            }
        );

        $this->transitioner()->apply($this->actor(self::ADMIN_ROLES), $parent, 'delete', true);

        self::assertSame([[$parent->getId(), true, NodeStatus::DELETED->value]], $seen);
        self::assertTrue($this->reload($child)->getStatus()->isDeleted());

        $undeleted = self::collectEvents(NodeUndeletedEvent::class);
        $this->transitioner()->apply(Actor::system(), $this->reload($parent), 'undelete', true);
        self::assertCount(1, $undeleted);
        self::assertTrue($this->reload($child)->getStatus()->isDraft());
    }

    /**
     * Bulk: every node is voted, disabled ones (locked) are skipped, each deleted node gets its event.
     */
    public function testApplyManySkipsDisabledNodes(): void
    {
        $first = $this->createNode('many-1', NodeStatus::DRAFT);
        $locked = $this->createNode('many-locked', NodeStatus::DRAFT, locked: true);
        $deleted = self::collectEvents(NodeDeletedEvent::class);

        $this->transitioner()->applyMany($this->actor(self::ADMIN_ROLES), [$first, $locked], 'delete', true);

        self::assertSame([$first->getId()], array_map(fn (NodeDeletedEvent $event) => $event->getNode()->getId(), $deleted->getArrayCopy()));
        self::assertTrue($this->reload($first)->getStatus()->isDeleted());
        self::assertTrue($this->reload($locked)->getStatus()->isDraft());
    }

    /**
     * A listener failing inside the transaction rolls every transition back and sends no message.
     */
    public function testFailingListenerRollsBack(): void
    {
        $node = $this->createNode('rollback', NodeStatus::PUBLISHED);
        $messages = \count(self::sentMessages());
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeDeletedEvent::class,
            fn () => throw new \RuntimeException('Listener failure.')
        );

        try {
            $this->transitioner()->apply($this->actor(self::ADMIN_ROLES), $node, 'delete');
            self::fail('The listener failure must be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failure.', $exception->getMessage());
        }

        self::assertCount($messages, self::sentMessages());
        static::getContainer()->get('doctrine')->resetManager();
        self::assertTrue($this->reload($node)->getStatus()->isPublished());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function createNode(string $suffix, NodeStatus $status, ?Node $parent = null, bool $locked = false): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        )->getNode();
        $node->setNodeName($this->prefix.'-'.$suffix);
        $node->setStatus($status);
        $node->setLocked($locked);
        $this->em()->flush();
        $this->created[] = (int) $node->getId();

        return $node;
    }

    private function versionCount(): int
    {
        return $this->em()->getRepository(UserLogEntry::class)->count([]);
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function transitioner(): NodeStatusTransitioner
    {
        return static::getContainer()->get(NodeStatusTransitioner::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
