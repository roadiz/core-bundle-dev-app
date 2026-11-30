<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/*
 * Realms on the Twig front-end: pages routed by NodeRouter (rendered here by
 * App\Controller\PageController, which checks no realm itself) must apply
 * DENY realms like GET /api/web_response_by_path does.
 */
final class RealmFrontTest extends WebTestCase
{
    private const PASSWORD = 'front-realm-password';

    private KernelBrowser $client;
    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        self::getContainer()->get('cache.app')->clear();
        parent::tearDown();
    }

    public function testPageWithoutRealmIsRendered(): void
    {
        $this->client->request('GET', $this->getPath($this->createPage()));

        self::assertResponseIsSuccessful();
    }

    public function testPasswordRealmChallengesPage(): void
    {
        $page = $this->createPage();
        $path = $this->getPath($page);
        $this->guard($page->getNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        self::assertStringStartsWith('PasswordQuery', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $this->client->request('GET', $path, ['password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
    }

    public function testRoleRealmDeniesAnonymousAndGrantsRole(): void
    {
        $page = $this->createPage();
        $path = $this->getPath($page);
        $role = $this->guard($page->getNode(), RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_DENY);

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHasHeader('WWW-Authenticate');

        $this->client->loginUser($this->createUser([$role]), 'main');
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
    }

    public function testHideBlocksRealmStillRendersPage(): void
    {
        $page = $this->createPage();
        $path = $this->getPath($page);
        $this->guard($page->getNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_HIDE_BLOCKS);

        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
    }

    /**
     * Same rule as the API: back-office users and preview mode get no exemption.
     */
    public function testBackendUserPreviewIsChallengedToo(): void
    {
        $page = $this->createPage();
        $path = $this->getPath($page);
        $this->guard($page->getNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);

        $superadmin = $this->em()->getRepository(Role::class)->findOneByName('ROLE_SUPERADMIN');
        self::assertInstanceOf(Role::class, $superadmin);
        $this->client->loginUser($this->createUser([$superadmin]), 'main');
        $this->client->request('GET', $path, ['_preview' => '1']);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return Role|null the realm role, for role realms
     */
    private function guard(Node $node, string $type, string $behaviour): ?Role
    {
        $em = $this->em();
        $role = null;
        $realm = new Realm();
        $realm->setName('front-realm-'.uniqid());
        $realm->setType($type);
        $realm->setBehaviour($behaviour);
        if (RealmInterface::TYPE_ROLE === $type) {
            $role = new Role('ROLE_FRONT_REALM_TEST_'.uniqid());
            $em->persist($role);
            $em->flush();
            $this->created[] = [Role::class, (int) $role->getId()];
            $realm->setRoleEntity($role);
        } else {
            $realm->setPlainPassword(self::PASSWORD);
        }
        $em->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $em->persist($realmNode);
        $em->flush();
        $this->created[] = [Realm::class, (int) $realm->getId()];
        $this->created[] = [RealmNode::class, (int) $realmNode->getId()];
        self::getContainer()->get('cache.app')->clear();

        return $role;
    }

    /**
     * @param array<Role> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('front-realm-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($role);
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    /**
     * Fixtures have no Page: the test creates a published one.
     */
    private function createPage(): NodesSources
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
        );
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setStatus(NodeStatus::PUBLISHED);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function getPath(NodesSources $source): string
    {
        return self::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
        ]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
