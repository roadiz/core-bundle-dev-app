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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The home page is a site-wide setting: only users without chroot may choose it.
 */
final class NodeHomeChrootTest extends WebTestCase
{
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        // Reverse order: users first, then children before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testUnchrootedUserSeesHomeField(): void
    {
        $client = self::createClient();
        $node = $this->createPage();
        $client->loginUser($this->createUser(null), 'main');

        $crawler = $client->request('GET', '/rz-admin/nodes/edit/' . $node->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#edit-node-form [name="node[home]"]'));
    }

    public function testChrootedUserCannotSetHome(): void
    {
        $client = self::createClient();
        $chroot = $this->createPage();
        $node = $this->createPage($chroot);
        $client->loginUser($this->createUser($chroot), 'main');

        $uri = '/rz-admin/nodes/edit/' . $node->getId();
        $crawler = $client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#edit-node-form [name="node[home]"]'));

        $this->submitWithHome($client, $uri);

        $this->em()->clear();
        self::assertFalse($this->em()->find(Node::class, $node->getId())?->isHome());
    }

    private function submitWithHome(KernelBrowser $client, string $uri): void
    {
        $crawler = $client->request('GET', $uri);
        $values = $crawler->filter('#edit-node-form')->form()->getPhpValues();
        $values['node']['home'] = '1';
        $client->request('POST', $uri, $values);
    }

    private function createPage(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)->generate($nodeType, $translation, $parent)->getNode();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function createUser(?Node $chroot): User
    {
        $user = new User();
        $user->setUsername('home-chroot-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'] as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
