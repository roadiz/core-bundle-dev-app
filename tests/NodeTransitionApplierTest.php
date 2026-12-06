<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Workflow\NodeTransitionApplier;
use RZ\Roadiz\CoreBundle\Workflow\PreAuthorizedNodeTransitions;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\Registry;

/**
 * NodeTransitionApplier votes each transition for an explicit actor, never for the current security token,
 * and the workflow guards still refuse locked nodes.
 */
final class NodeTransitionApplierTest extends KernelTestCase
{
    private const array STATUS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE'];

    private string $token;

    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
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
     * Without any current security token, the workflow guards alone refuse every transition:
     * the actor token is what grants it.
     *
     * @return iterable<string, array{string, NodeStatus, NodeStatus, list<string>}>
     */
    public static function grantedTransitionProvider(): iterable
    {
        yield 'publish' => ['publish', NodeStatus::DRAFT, NodeStatus::PUBLISHED, self::STATUS_ROLES];
        yield 'reject' => ['reject', NodeStatus::PUBLISHED, NodeStatus::DRAFT, self::STATUS_ROLES];
        yield 'review' => ['review', NodeStatus::DRAFT, NodeStatus::PENDING, self::STATUS_ROLES];
        yield 'archive' => ['archive', NodeStatus::PUBLISHED, NodeStatus::ARCHIVED, self::STATUS_ROLES];
        yield 'unarchive' => ['unarchive', NodeStatus::ARCHIVED, NodeStatus::DRAFT, self::STATUS_ROLES];
        yield 'delete' => ['delete', NodeStatus::DRAFT, NodeStatus::DELETED, self::DELETE_ROLES];
        yield 'undelete' => ['undelete', NodeStatus::DELETED, NodeStatus::DRAFT, self::DELETE_ROLES];
    }

    /**
     * @dataProvider grantedTransitionProvider
     *
     * @param list<string> $roles
     */
    public function testActorAppliesTransitionWithoutCurrentToken(string $transition, NodeStatus $from, NodeStatus $to, array $roles): void
    {
        $node = $this->createNode($transition, $from);
        self::assertFalse($this->registry()->get($node)->can($node, $transition));

        $this->applier()->apply($this->actor($roles), $node, $transition);

        self::assertSame($to, $node->getStatus());
        $this->assertNoMarkLeft($node, $transition);
    }

    /**
     * Without the delete role for delete and undelete, or the status role otherwise, the actor is refused
     * even when the current security token is a superadmin.
     *
     * @dataProvider grantedTransitionProvider
     *
     * @param list<string> $roles
     */
    public function testActorWithoutRoleIsDeniedWhateverCurrentToken(string $transition, NodeStatus $from, NodeStatus $to, array $roles): void
    {
        $node = $this->createNode('denied-'.$transition, $from);
        $this->setCurrentToken($this->userToken(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']));
        $weaker = \in_array('ROLE_ACCESS_NODES_DELETE', $roles, true) ? self::STATUS_ROLES : self::DELETE_ROLES;

        foreach ([['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $weaker] as $actorRoles) {
            try {
                $this->applier()->apply($this->actor($actorRoles), $node, $transition);
                self::fail(implode(', ', $actorRoles).' must be denied.');
            } catch (AccessDeniedException) {
            }
            self::assertSame($from, $node->getStatus());
        }
    }

    public function testChrootedActorCannotChangeItsChrootStatus(): void
    {
        $chroot = $this->createNode('chroot', NodeStatus::DRAFT);
        $child = $this->createNode('chroot-child', NodeStatus::DRAFT, $chroot);
        $actor = $this->actor(self::STATUS_ROLES, $chroot);

        try {
            $this->applier()->apply($actor, $chroot, 'publish');
            self::fail('A chrooted actor must not publish its chroot.');
        } catch (AccessDeniedException) {
        }
        $this->applier()->apply($actor, $child, 'publish');

        self::assertTrue($chroot->getStatus()->isDraft());
        self::assertTrue($child->getStatus()->isPublished());
    }

    public function testLockedNodeIsRefusedToSuperadminActor(): void
    {
        $node = $this->createNode('locked', NodeStatus::DRAFT, locked: true);

        try {
            $this->applier()->apply($this->actor(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']), $node, 'publish');
            self::fail('A locked node must not change its status.');
        } catch (NotEnabledTransitionException $exception) {
            self::assertSame('A locked node cannot change its status.', $exception->getTransitionBlockerList()->getIterator()->current()->getMessage());
        }

        self::assertTrue($node->getStatus()->isDraft());
        $this->assertNoMarkLeft($node, 'publish');
    }

    public function testRecursiveDeletionLeavesLockedChildIntact(): void
    {
        $parent = $this->createNode('parent', NodeStatus::PUBLISHED);
        $locked = $this->createNode('locked-child', NodeStatus::PUBLISHED, $parent, true);
        $lockedGrandChild = $this->createNode('locked-grandchild', NodeStatus::PUBLISHED, $locked);
        $sibling = $this->createNode('sibling', NodeStatus::DRAFT, $parent);

        $this->applier()->applyRecursively($this->actor(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']), $this->reload($parent), 'delete');
        $this->em()->flush();

        self::assertTrue($this->reload($parent)->getStatus()->isDeleted());
        self::assertTrue($this->reload($sibling)->getStatus()->isDeleted());
        self::assertTrue($this->reload($locked)->getStatus()->isPublished());
        // As NodeHandler does, descendants of a locked node are still traversed.
        self::assertTrue($this->reload($lockedGrandChild)->getStatus()->isDeleted());
    }

    /**
     * Every descendant is voted before any transition: one refused descendant leaves the whole tree unchanged.
     */
    public function testRecursiveTransitionIsDeniedWhenOneDescendantIsDenied(): void
    {
        $parent = $this->createNode('strict-parent', NodeStatus::DRAFT);
        $child = $this->createNode('strict-child', NodeStatus::DRAFT, $parent);
        $denied = $this->createNode('strict-denied', NodeStatus::DRAFT, $child);
        $deniedId = (int) $denied->getId();

        $applier = $this->applier(new class(static::getContainer()->get('security.access.decision_manager'), $deniedId) implements AccessDecisionManagerInterface {
            public function __construct(private readonly AccessDecisionManagerInterface $inner, private readonly int $deniedId)
            {
            }

            #[\Override]
            public function decide(TokenInterface $token, array $attributes, mixed $object = null): bool
            {
                return !($object instanceof Node && $object->getId() === $this->deniedId)
                    && $this->inner->decide($token, $attributes, $object);
            }
        });

        try {
            $applier->applyRecursively($this->actor(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']), $this->reload($parent), 'publish');
            self::fail('A denied descendant must deny the recursive transition.');
        } catch (AccessDeniedException $exception) {
            $subject = $exception->getSubject();
            self::assertInstanceOf(Node::class, $subject);
            self::assertSame($deniedId, $subject->getId());
        }
        $this->em()->flush();

        foreach ([$parent, $child, $denied] as $node) {
            self::assertTrue($this->reload($node)->getStatus()->isDraft());
        }
    }

    /**
     * A project voter (or NodeVoter override) refusing the atomic attribute a workflow guard votes
     * also refuses the transition through the applier: the composite attributes never bypass it.
     *
     * @dataProvider grantedTransitionProvider
     *
     * @param list<string> $roles
     */
    public function testGuardAttributeRefusalIsNotBypassed(string $transition, NodeStatus $from, NodeStatus $to, array $roles): void
    {
        $node = $this->createNode('guard-'.$transition, $from);
        $refused = \in_array('ROLE_ACCESS_NODES_DELETE', $roles, true) ? NodeVoter::DELETE : NodeVoter::EDIT_STATUS;

        $applier = $this->applier(new class(static::getContainer()->get('security.access.decision_manager'), $refused) implements AccessDecisionManagerInterface {
            public function __construct(private readonly AccessDecisionManagerInterface $inner, private readonly string $refused)
            {
            }

            #[\Override]
            public function decide(TokenInterface $token, array $attributes, mixed $object = null): bool
            {
                return !\in_array($this->refused, $attributes, true) && $this->inner->decide($token, $attributes, $object);
            }
        });

        try {
            $applier->apply($this->actor($roles), $node, $transition);
            self::fail($refused.' refused must deny '.$transition.'.');
        } catch (AccessDeniedException) {
        }
        self::assertSame($from, $node->getStatus());
    }

    /**
     * The system actor is not voted on: no role, no current token. Locked nodes are still refused.
     */
    public function testSystemActorAppliesWithoutVote(): void
    {
        $node = $this->createNode('system', NodeStatus::DRAFT);
        $locked = $this->createNode('system-locked', NodeStatus::DRAFT, locked: true);

        $this->applier()->apply(Actor::system(), $node, 'publish');
        self::assertTrue($node->getStatus()->isPublished());
        $this->assertNoMarkLeft($node, 'publish');

        try {
            $this->applier()->apply(Actor::system(), $locked, 'publish');
            self::fail('A locked node must not change its status, even for the system.');
        } catch (NotEnabledTransitionException) {
        }
        self::assertTrue($locked->getStatus()->isDraft());
    }

    /**
     * A read-only actor (e.g. read-only API token) is refused before any vote, even as superadmin.
     */
    public function testReadOnlyActorIsRefused(): void
    {
        $parent = $this->createNode('read-only', NodeStatus::DRAFT);
        $child = $this->createNode('read-only-child', NodeStatus::DRAFT, $parent);
        $token = $this->userToken(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        $actor = Actor::fromToken($token);

        foreach ([
            fn () => $this->applier()->apply($actor, $parent, 'publish'),
            fn () => $this->applier()->applyRecursively($actor, $parent, 'publish'),
        ] as $call) {
            try {
                $call();
                self::fail('A read-only actor must be refused.');
            } catch (ReadOnlyActorException) {
            }
        }
        self::assertTrue($parent->getStatus()->isDraft());
        self::assertTrue($child->getStatus()->isDraft());
    }

    public function testUnknownTransitionIsRefused(): void
    {
        $node = $this->createNode('unknown', NodeStatus::DRAFT);

        $this->expectException(\InvalidArgumentException::class);
        $this->applier()->apply($this->actor(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']), $node, 'unknown');
    }

    /**
     * Simulates a worker (FrankenPHP, Messenger) that reuses the same container between requests:
     * the kernel resetter clears a mark left by an interrupted request, without rebuilding the service.
     */
    public function testWorkerResetClearsMarks(): void
    {
        $node = $this->createNode('worker', NodeStatus::DRAFT);
        $marks = static::getContainer()->get(PreAuthorizedNodeTransitions::class);

        $marks->run($node, 'publish', function () use ($marks, $node): void {
            self::assertTrue($marks->isPreAuthorized($node, 'publish'));
            static::getContainer()->get('services_resetter')->reset();
            self::assertFalse($marks->isPreAuthorized($node, 'publish'));
        });

        self::assertSame($marks, static::getContainer()->get(PreAuthorizedNodeTransitions::class));
        // The next "request" of the worker, without current token, is guarded as usual.
        self::assertFalse($this->registry()->get($node)->can($node, 'publish'));
    }

    private function assertNoMarkLeft(Node $node, string $transition): void
    {
        self::assertFalse(static::getContainer()->get(PreAuthorizedNodeTransitions::class)->isPreAuthorized($node, $transition));
        self::assertFalse($this->registry()->get($node)->can($node, $transition));
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, ?Node $chroot = null): Actor
    {
        return Actor::fromToken($this->userToken($roles, $chroot));
    }

    /**
     * @param list<string> $roles
     */
    private function userToken(array $roles, ?Node $chroot = null): UsernamePasswordToken
    {
        $user = new User();
        $user->setUsername('node-transition-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $user->setChroot($chroot);

        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    private function setCurrentToken(?TokenInterface $token): void
    {
        static::getContainer()->get('security.token_storage')->setToken($token);
    }

    private function createNode(string $suffix, NodeStatus $status, ?Node $parent = null, bool $locked = false): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $node = $source->getNode();
        $node->setNodeName('nta-'.$this->token.'-'.$suffix);
        $node->setStatus($status);
        $node->setLocked($locked);
        $this->em()->flush();
        $this->created[] = (int) $node->getId();

        return $node;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    /**
     * Built by hand: the container removes the service until something uses it.
     */
    private function applier(?AccessDecisionManagerInterface $accessDecisionManager = null): NodeTransitionApplier
    {
        $container = static::getContainer();

        return new NodeTransitionApplier(
            $this->registry(),
            new ActorAuthorizationChecker($accessDecisionManager ?? $container->get('security.access.decision_manager')),
            $container->get(PreAuthorizedNodeTransitions::class),
        );
    }

    private function registry(): Registry
    {
        return static::getContainer()->get('workflow.registry');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
