<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Emptying the trash, from the back-office or with the nodes:empty-trash command, keeps the deleted nodes
 * that are a user chroot or one of its ancestors: users keep their chroot. Other deleted nodes are removed.
 */
final class NodeEmptyTrashChrootTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        try {
            $em = $this->em();
            $em->clear();
            // Users first (they reference chroot nodes), then nodes, children before parents.
            foreach (array_reverse($this->created) as [$class, $id]) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testBackofficeKeepsDeletedNodesHoldingAChroot(): void
    {
        [$root, $chroot, $other, $user] = $this->createTrash();
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER']), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/nodes/empty-trash');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form.uk-form-stacked')->form());
        self::assertResponseRedirects();

        $this->assertTrashKeptChroot($root, $chroot, $other, $user);
    }

    public function testCommandKeepsDeletedNodesHoldingAChroot(): void
    {
        [$root, $chroot, $other, $user] = $this->createTrash();
        $application = new Application(self::$kernel ?? throw new \LogicException('Kernel is not booted.'));

        $tester = new CommandTester($application->find('nodes:empty-trash'));
        $tester->execute([], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $rootName = $this->em()->find(Node::class, $root)?->getNodeName();
        self::assertNotNull($rootName);
        self::assertStringContainsString($rootName, $tester->getDisplay());
        $this->assertTrashKeptChroot($root, $chroot, $other, $user);
    }

    /**
     * A deleted root holding a published chroot, a deleted node being another user chroot below it,
     * and an unrelated deleted node. Ids are returned as removed entities lose theirs.
     *
     * @return array{int, int, int, int}
     */
    private function createTrash(): array
    {
        $root = $this->createNode(Node::DELETED);
        $chroot = $this->createNode(Node::PUBLISHED, $root);
        $deletedChroot = $this->createNode(Node::DELETED, $chroot);
        $other = $this->createNode(Node::DELETED);
        $user = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $this->createUser(['ROLE_BACKEND_USER'], $deletedChroot);

        return [(int) $root->getId(), (int) $deletedChroot->getId(), (int) $other->getId(), (int) $user->getId()];
    }

    private function assertTrashKeptChroot(int $rootId, int $chrootId, int $otherId, int $userId): void
    {
        $em = $this->em();
        $em->clear();
        self::assertNotNull($em->find(Node::class, $rootId));
        self::assertNotNull($em->find(Node::class, $chrootId));
        self::assertNull($em->find(Node::class, $otherId));
        self::assertNotNull($em->find(User::class, $userId)?->getChroot());
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('empty-trash-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $name) {
            $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(Role::class, $role);
            $user->addRoleEntity($role);
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createNode(int $status, ?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
        $node->setStatus($status);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
