<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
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
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_REALM_NODES'];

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
        return '/rz-admin/nodes/realms/'.$node->getId().'/delete/'.$realmNode->getId();
    }

    private function createRealmNode(Node $node): RealmNode
    {
        $realm = new Realm();
        $realm->setName('realm-node-delete-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole('ROLE_REALM_NODE_DELETE_TEST');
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
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation, parent: $parent)
            ->getNode();
    }

    private function createUser(Node $chroot): User
    {
        $user = new User();
        $user->setUsername('realm-node-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(self::ROLES);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
