<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Console\NodesEmptyTrashCommand;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\TrashManager;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * TrashManager removes deleted root nodes with their children for an explicit actor, checks without any effect,
 * and backs both the back-office empty-trash page and the nodes:empty-trash command.
 */
final class NodeEmptyTrashTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_DELETE'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'net-'.substr(md5(uniqid('', true)), 0, 10);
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
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCheckHasNoEffect(): void
    {
        $root = $this->createNode('check', NodeStatus::DELETED);
        $this->createNode('check-child', NodeStatus::DELETED, $root);
        $deleted = $this->repository()->countDeleted();
        $versions = $this->em()->getRepository(UserLogEntry::class)->count([]);
        $messages = \count(self::sentMessages());

        $result = $this->trashManager()->check($this->actor(self::DELETE_ROLES, readOnly: true));

        self::assertTrue($result->isValid());
        self::assertSame(['nodes/trash/count' => ['from' => $deleted, 'to' => 0]], $result->changes);
        self::assertGreaterThanOrEqual(2, $deleted);
        self::assertSame($deleted, $this->repository()->countDeleted());
        self::assertSame($versions, $this->em()->getRepository(UserLogEntry::class)->count([]));
        self::assertCount($messages, self::sentMessages());
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Node::class, $root->getId()));
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $root = $this->createNode('read-only', NodeStatus::DELETED);
        $actor = $this->actor(self::DELETE_ROLES, readOnly: true);

        $this->trashManager()->check($actor);
        try {
            $this->trashManager()->emptyTrash($actor);
            self::fail('A read-only actor must not empty the trash.');
        } catch (ReadOnlyActorException) {
        }
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Node::class, $root->getId()));
    }

    public function testActorWithoutDeleteRoleOrWithChrootIsDenied(): void
    {
        $chroot = $this->createNode('chroot', NodeStatus::PUBLISHED);
        $root = $this->createNode('denied', NodeStatus::DELETED, $chroot);

        foreach ([
            'no delete role' => $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']),
            'chroot' => $this->actor(self::DELETE_ROLES, chroot: $chroot),
        ] as $label => $actor) {
            foreach (['check', 'emptyTrash'] as $method) {
                try {
                    $this->trashManager()->{$method}($actor);
                    self::fail(sprintf('%s: %s must be denied.', $label, $method));
                } catch (AccessDeniedException) {
                }
            }
        }
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Node::class, $root->getId()));
    }

    /**
     * Only deleted roots are listed: a deleted child goes with its root, a live sibling of the root stays.
     */
    public function testEmptyTrashRemovesDeletedRootsWithChildren(): void
    {
        $parent = $this->createNode('parent', NodeStatus::PUBLISHED);
        $root = $this->createNode('root', NodeStatus::DELETED, $parent);
        $child = $this->createNode('child', NodeStatus::DELETED, $root);
        $grandChild = $this->createNode('grand-child', NodeStatus::DRAFT, $child);
        $sibling = $this->createNode('sibling', NodeStatus::DRAFT, $parent);

        $removedIds = [$root->getId(), $child->getId(), $grandChild->getId()];
        $roots = array_map(fn (Node $node) => $node->getId(), $this->repository()->findDeletedRoots());
        self::assertContains($root->getId(), $roots);
        self::assertNotContains($child->getId(), $roots);

        self::assertSame(\count($roots), $this->trashManager()->emptyTrash(Actor::system()));

        $this->em()->clear();
        self::assertSame(0, $this->repository()->countDeleted());
        foreach ($removedIds as $id) {
            self::assertNull($this->em()->find(Node::class, $id));
        }
        self::assertNotNull($this->em()->find(Node::class, $parent->getId()));
        self::assertNotNull($this->em()->find(Node::class, $sibling->getId()));
        self::assertSame(['username' => 'system'], $this->trashLogContext());
    }

    public function testEmptyTrashHonoursLimit(): void
    {
        $this->createNode('limit-1', NodeStatus::DELETED);
        $this->createNode('limit-2', NodeStatus::DELETED);
        $roots = \count($this->repository()->findDeletedRoots());

        self::assertSame(1, $this->trashManager()->emptyTrash(Actor::system(), 1));

        $this->em()->clear();
        self::assertCount($roots - 1, $this->repository()->findDeletedRoots());
    }

    /**
     * Removing a deleted root would cascade to the chroot node it holds and lift the user's restriction:
     * such roots stay in the trash, with a warning, while the other roots go.
     */
    public function testEmptyTrashKeepsRootsHoldingAChroot(): void
    {
        $chrootRoot = $this->createNode('chroot-root', NodeStatus::DELETED);
        $parentRoot = $this->createNode('chroot-parent', NodeStatus::DELETED);
        $chrootChild = $this->createNode('chroot-child', NodeStatus::DELETED, $parentRoot);
        $otherId = $this->createNode('chroot-other', NodeStatus::DELETED)->getId();
        $rootUser = $this->createUser(self::DELETE_ROLES, $chrootRoot);
        $childUser = $this->createUser(self::DELETE_ROLES, $chrootChild);

        $result = $this->trashManager()->check(Actor::system());
        self::assertSame(3, $result->changes['nodes/trash/count']['to']);
        self::assertCount(2, $result->warnings);
        self::assertStringContainsString($chrootRoot->getNodeName(), $result->warnings[0].$result->warnings[1]);
        self::assertStringContainsString('#'.$childUser->getId(), $result->warnings[0].$result->warnings[1]);

        // The limit counts removable roots only: kept roots never fill a batch.
        while (0 < $this->trashManager()->emptyTrash(Actor::system(), 1)) {
            $this->em()->clear();
        }

        $this->em()->clear();
        self::assertNull($this->em()->find(Node::class, $otherId));
        foreach ([$chrootRoot, $parentRoot, $chrootChild] as $node) {
            self::assertNotNull($this->em()->find(Node::class, $node->getId()));
        }
        self::assertSame($chrootRoot->getId(), $this->em()->find(User::class, $rootUser->getId())?->getChroot()?->getId());
        self::assertSame($chrootChild->getId(), $this->em()->find(User::class, $childUser->getId())?->getChroot()?->getId());
        self::assertSame(3, $this->repository()->countDeleted());
    }

    public function testCommandStopsWhenOnlyRootsHoldingAChrootRemain(): void
    {
        $root = $this->createNode('command-chroot', NodeStatus::DELETED);
        $this->createUser(self::DELETE_ROLES, $root);
        $command = static::getContainer()->get(NodesEmptyTrashCommand::class);

        $tester = new CommandTester($command);
        $tester->execute([], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($root->getNodeName(), $tester->getDisplay());
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Node::class, $root->getId()));
    }

    /**
     * The users.chroot_id foreign key restricts: any other path that deletes a chroot node fails.
     */
    public function testChrootNodeCannotBeDeleted(): void
    {
        $chroot = $this->createNode('chroot-fk', NodeStatus::PUBLISHED);
        $user = $this->createUser(self::DELETE_ROLES, $chroot);

        try {
            $this->em()->getConnection()->delete('nodes', ['id' => $chroot->getId()]);
            self::fail('Deleting a chroot node must fail.');
        } catch (ForeignKeyConstraintViolationException) {
        }
        $this->em()->clear();
        self::assertSame($chroot->getId(), $this->em()->find(User::class, $user->getId())?->getChroot()?->getId());
    }

    public function testCommandEmptiesTrash(): void
    {
        $root = $this->createNode('command', NodeStatus::DELETED);
        $this->createNode('command-child', NodeStatus::DELETED, $root);
        $command = static::getContainer()->get(NodesEmptyTrashCommand::class);

        $tester = new CommandTester($command);
        $tester->execute([], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('has been emptied', $tester->getDisplay());
        self::assertSame(0, $this->repository()->countDeleted());

        $tester->execute([], ['interactive' => false]);
        self::assertStringContainsString('already empty', $tester->getDisplay());
    }

    public function testBackofficeEmptiesTrash(): void
    {
        $rootId = $this->createNode('backoffice', NodeStatus::DELETED)->getId();
        $this->login(self::DELETE_ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/empty-trash');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form.uk-form-stacked')->form());

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertNull($this->em()->find(Node::class, $rootId));
        self::assertSame(0, $this->repository()->countDeleted());
    }

    public function testBackofficeWarnsAboutRootsHoldingAChroot(): void
    {
        $chrootRoot = $this->createNode('backoffice-kept', NodeStatus::DELETED);
        $this->createUser(self::DELETE_ROLES, $chrootRoot);
        $this->login(self::DELETE_ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/empty-trash');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form.uk-form-stacked')->form());

        self::assertResponseRedirects();
        $warnings = $this->client->getRequest()->getSession()->getFlashBag()->get('warning');
        self::assertCount(1, $warnings);
        self::assertStringContainsString($chrootRoot->getNodeName(), $warnings[0]);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Node::class, $chrootRoot->getId()));
    }

    public function testBackofficeDeniesChrootedUser(): void
    {
        $chroot = $this->createNode('backoffice-chroot', NodeStatus::PUBLISHED);
        $this->login(self::DELETE_ROLES, $chroot);

        $this->client->request('GET', '/rz-admin/nodes/empty-trash');

        self::assertResponseStatusCodeSame(403);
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
    private function login(array $roles, ?Node $chroot = null): void
    {
        $this->client->loginUser($this->createUser($roles, $chroot), 'main');
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        if (null !== $chroot) {
            $user->setChroot($this->em()->find(Node::class, $chroot->getId()));
        }
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createNode(string $suffix, NodeStatus $status, ?Node $parent = null): Node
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
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    /**
     * @return array<mixed>|null the context of the last trash journal record
     */
    private function trashLogContext(): ?array
    {
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $message = static::getContainer()->get('translator')->trans('node.trash.emptied');
        $records = array_filter($handler->getRecords(), fn ($record) => $record->message === $message);

        return [] === $records ? null : end($records)->context;
    }

    private function repository(): AllStatusesNodeRepository
    {
        return static::getContainer()->get(AllStatusesNodeRepository::class);
    }

    private function trashManager(): TrashManager
    {
        return static::getContainer()->get(TrashManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
