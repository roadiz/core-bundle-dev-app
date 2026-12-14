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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office realm pages grant and deny access from the realms role, and the realms page
 * of a node from the realm nodes role: each page keeps the exact roles it required
 * before going through RealmManagementVoter.
 */
final class RealmAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'realms' => ['ROLE_ACCESS_REALMS'],
        'realm nodes' => ['ROLE_ACCESS_REALM_NODES'],
        'realms + realm nodes' => ['ROLE_ACCESS_REALMS', 'ROLE_ACCESS_REALM_NODES'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Realms created by requests are looked up by name; realm nodes are deleted in cascade.
        $created = [];
        foreach ($em->getRepository(Realm::class)->findAll() as $realm) {
            if (str_starts_with($realm->getName(), $this->namePrefix())) {
                $created[] = [Realm::class, (int) $realm->getId()];
            }
        }
        foreach ([...$created, ...array_reverse($this->created)] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function realmPageProvider(): iterable
    {
        yield 'realm list' => ['/rz-admin/realms'];
        yield 'realm add' => ['/rz-admin/realms/add'];
        yield 'realm edit' => ['/rz-admin/realms/edit/{realm}'];
        yield 'realm delete' => ['/rz-admin/realms/delete/{realm}'];
    }

    /**
     * @dataProvider realmPageProvider
     */
    public function testRealmPageIsGrantedFromRealmsRoleOnly(string $page): void
    {
        $url = strtr($page, ['{realm}' => (string) $this->createRealm()->getId()]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles, 'ROLE_ACCESS_REALMS') ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testRealmBulkDeleteIsNotRouted(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $this->client->request('POST', '/rz-admin/realms/bulk-delete');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAddRealmIsGrantedFromRealmsRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/realms/add');
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALMS')) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/realms/add', ['realm' => ['name' => $this->namePrefix().'_denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_add_'.++$i;
            $form = $crawler->filter('#edit-realm-form')->form([
                'realm[name]' => $name,
                'realm[type]' => RealmInterface::TYPE_ROLE,
                'realm[behaviour]' => RealmInterface::BEHAVIOUR_DENY,
                'realm[role]' => 'ROLE_ACCESS_REALMS',
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findRealm($name), $label);
        }
        self::assertNull($this->findRealm($this->namePrefix().'_denied'));
    }

    public function testEditRealmIsGrantedFromRealmsRoleOnly(): void
    {
        $realm = $this->createRealm();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/realms/edit/'.$realm->getId());
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALMS')) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_edited_'.uniqid();
            $form = $crawler->filter('#edit-realm-form')->form(['realm[name]' => $name, 'realm[role]' => 'ROLE_ACCESS_REALMS']);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findRealm($name), $label);
        }
    }

    public function testDeleteRealmIsGrantedFromRealmsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $realm = $this->createRealm();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/realms/delete/'.$realm->getId());
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALMS')) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/realms/delete/'.$realm->getId(), ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findRealm($realm->getName()), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/realms', 302, $label);
            self::assertNull($this->findRealm($realm->getName()), $label);
        }
    }

    public function testNodeRealmsPageIsGrantedFromRealmNodesRoleOnly(): void
    {
        $node = $this->createNode();
        $realmNode = $this->createRealmNode($node, $this->createRealm());
        $editRealmLink = '.content-table a[href="/rz-admin/realms/edit/'.$realmNode->getRealm()->getId().'"]';

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/nodes/realms/'.$node->getId());
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALM_NODES')) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            self::assertResponseStatusCodeSame(200, $label);
            // The realm name and edit button link to the realm edit page for users granted the realms role only.
            self::assertCount($this->isGranted($roles, 'ROLE_ACCESS_REALMS') ? 2 : 0, $crawler->filter($editRealmLink), $label);
        }
    }

    public function testJoinRealmIsGrantedFromRealmNodesRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $node = $this->createNode();
            $realm = $this->createRealm();
            $this->client->loginUser($this->createUser($roles), 'main');
            $url = '/rz-admin/nodes/realms/'.$node->getId();
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALM_NODES')) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['realm_node' => [
                    'realm' => (string) $realm->getId(),
                    'inheritanceType' => RealmInterface::INHERITANCE_ROOT,
                ]]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertCount(0, $this->findRealmNodes($node), $label);
                continue;
            }
            // Any realm can be joined, without the realms role.
            $form = $crawler->filter('form[name="realm_node"]')->form([
                'realm_node[realm]' => (string) $realm->getId(),
                'realm_node[inheritanceType]' => RealmInterface::INHERITANCE_ROOT,
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects($url, 302, $label);
            self::assertCount(1, $this->findRealmNodes($node), $label);
        }
    }

    public function testLeaveRealmIsGrantedFromRealmNodesRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $node = $this->createNode();
            $realmNode = $this->createRealmNode($node, $this->createRealm());
            $this->client->loginUser($this->createUser($roles), 'main');
            $url = '/rz-admin/nodes/realms/'.$node->getId().'/delete/'.$realmNode->getId();
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, 'ROLE_ACCESS_REALM_NODES')) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertCount(1, $this->findRealmNodes($node), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/nodes/realms/'.$node->getId(), 302, $label);
            self::assertCount(0, $this->findRealmNodes($node), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles, string $role): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array($role, $roles, true);
    }

    private function namePrefix(): string
    {
        return 'realm_access_'.$this->token;
    }

    private function findRealm(string $name): ?Realm
    {
        $this->em()->clear();

        return $this->em()->getRepository(Realm::class)->findOneBy(['name' => $name]);
    }

    /**
     * @return list<RealmNode>
     */
    private function findRealmNodes(Node $node): array
    {
        $this->em()->clear();

        return array_values($this->em()->getRepository(RealmNode::class)->findBy(['node' => $node->getId()]));
    }

    private function createRealm(): Realm
    {
        $realm = new Realm();
        $realm->setName($this->namePrefix().'_'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole('ROLE_REALM_ACCESS_TEST');
        $this->em()->persist($realm);
        $this->em()->flush();

        return $realm;
    }

    private function createRealmNode(Node $node, Realm $realm): RealmNode
    {
        $realmNode = new RealmNode();
        $realmNode->setNode($this->em()->find(Node::class, $node->getId()) ?? $node);
        $realmNode->setRealm($this->em()->find(Realm::class, $realm->getId()) ?? $realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->em()->persist($realmNode);
        $this->em()->flush();

        return $realmNode;
    }

    private function createNode(): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $node = $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('realm-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
