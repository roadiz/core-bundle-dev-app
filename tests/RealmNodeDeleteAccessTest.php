<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Detaching a realm from a node requires the realm edition right on that node,
 * and the realm node must belong to the node of the URL.
 */
final class RealmNodeDeleteAccessTest extends WebTestCase
{
    private const ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_REALM_NODES'];

    /**
     * Removal order: users and realm nodes reference nodes, realms and roles.
     */
    private const CLEANUP = [User::class, RealmNode::class, Realm::class, Node::class, Role::class];

    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach (self::CLEANUP as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        $this->clearAppCache();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (self::CLEANUP as $class) {
            $ids = array_diff($this->ids($class), $this->existingIds[$class]);
            // Children were created after their parent: remove them first.
            rsort($ids);
            foreach ($ids as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        $this->clearAppCache();
        parent::tearDown();
    }

    public function testRealmNodeOfAnotherNodeIsNotFound(): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $foreignRealmNode = $this->createRealmNode($this->createNode());
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('GET', $this->deleteUrl($inside, $foreignRealmNode));

        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->em()->find(RealmNode::class, $foreignRealmNode->getId()));
    }

    public function testChrootedUserCannotDetachRealmOutsideChroot(): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $outside = $this->createNode();
        $realmNode = $this->createRealmNode($outside);
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('GET', $this->deleteUrl($outside, $realmNode));

        self::assertResponseStatusCodeSame(403);
    }

    public function testChrootedUserCanDetachRealmInsideChroot(): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $realmNode = $this->createRealmNode($inside);
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('GET', $this->deleteUrl($inside, $realmNode));

        self::assertResponseIsSuccessful();
    }

    private function deleteUrl(Node $node, RealmNode $realmNode): string
    {
        return '/rz-admin/nodes/realms/' . $node->getId() . '/delete/' . $realmNode->getId();
    }

    private function createRealmNode(Node $node): RealmNode
    {
        $realm = new Realm();
        $realm->setName('realm-node-delete-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRoleEntity($this->em()->getRepository(Role::class)->findOneByName('ROLE_REALM_NODE_DELETE_TEST'));
        $this->em()->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->em()->persist($realmNode);
        $this->em()->flush();

        return $realmNode;
    }

    private function createNode(?Node $parent = null): Node
    {
        $nodeType = $this->service(NodeTypes::class)->get('Page');
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $this->service(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
    }

    private function createUser(Node $chroot): User
    {
        $user = new User();
        $user->setUsername('realm-node-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (self::ROLES as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function ids(string $class): array
    {
        return array_map('intval', $this->em()->createQueryBuilder()
            ->select('e.id')->from($class, 'e')
            ->getQuery()->getSingleColumnResult());
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function clearAppCache(): void
    {
        $cache = self::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }
}
