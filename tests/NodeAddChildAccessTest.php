<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Adding a child node from the back-office requires the right to create under the parent node.
 */
final class NodeAddChildAccessTest extends WebTestCase
{
    public function testChrootedUserCannotAddChildOutsideChroot(): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $outside = $this->createNode();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $chroot), 'main');

        $client->request('GET', '/rz-admin/nodes/add-child/'.$outside->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testUserWithoutNodesRoleCannotAddChild(): void
    {
        $client = self::createClient();
        $parent = $this->createNode();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');

        $client->request('GET', '/rz-admin/nodes/add-child/'.$parent->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testChrootedUserCanAddChildInsideChroot(): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $chroot), 'main');

        $client->request('GET', '/rz-admin/nodes/add-child/'.$chroot->getId());
        self::assertResponseIsSuccessful();

        $client->request('GET', '/rz-admin/nodes/add-child/'.$inside->getId());
        self::assertResponseIsSuccessful();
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

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('add-child-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
