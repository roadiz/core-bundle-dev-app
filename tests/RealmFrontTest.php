<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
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
    private const string PASSWORD = 'front-realm-password';
    private const string ROLE = 'ROLE_FRONT_REALM_TEST';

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
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
            }
        }
        $em->flush();
        self::getContainer()->get('cache.app')->clear();
        parent::tearDown();
    }

    public function testPageWithoutRealmIsRendered(): void
    {
        $this->client->request('GET', $this->getChildPath());

        self::assertResponseIsSuccessful();
    }

    public function testPasswordRealmChallengesPage(): void
    {
        $path = $this->getChildPath();
        $this->guard($this->getChildNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);

        $this->assertPasswordChallenge($path);

        $this->client->request('GET', $path, ['password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
    }

    public function testPasswordRealmChallengesHomePage(): void
    {
        $locale = self::getContainer()->get(TranslationRepository::class)->findDefault()?->getLocale() ?? 'en';
        $this->guard($this->getHomeNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);

        $this->assertPasswordChallenge('/');
        $this->assertPasswordChallenge('/'.$locale);

        $this->client->request('GET', '/', ['password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
    }

    public function testRoleRealmDeniesAnonymousAndGrantsRole(): void
    {
        $path = $this->getChildPath();
        $this->guard($this->getChildNode(), RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_DENY);

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHasHeader('WWW-Authenticate');

        $this->client->loginUser($this->createUser([self::ROLE]), 'main');
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
    }

    public function testHideBlocksRealmStillRendersPage(): void
    {
        $path = $this->getChildPath();
        $this->guard($this->getChildNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_HIDE_BLOCKS);

        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
    }

    /**
     * Same rule as the API: back-office users and preview mode get no exemption.
     */
    public function testBackendUserPreviewIsChallengedToo(): void
    {
        $path = $this->getChildPath();
        $this->guard($this->getChildNode(), RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);

        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $this->client->request('GET', $path, ['_preview' => '1']);
        self::assertResponseStatusCodeSame(401);
    }

    private function assertPasswordChallenge(string $path): void
    {
        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame(401, sprintf('Path "%s" must answer 401.', $path));
        self::assertStringStartsWith('PasswordQuery', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    private function guard(Node $node, string $type, string $behaviour): void
    {
        $em = $this->em();
        $realm = new Realm();
        $realm->setName('front-realm-'.uniqid());
        $realm->setType($type);
        $realm->setBehaviour($behaviour);
        if (RealmInterface::TYPE_ROLE === $type) {
            $realm->setRole(self::ROLE);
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
    }

    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('front-realm-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function getHomeNode(): Node
    {
        return $this->em()->getRepository(Node::class)->findOneBy(['home' => true]) ?? $this->fail('Home node is missing.');
    }

    private function getChildNode(): Node
    {
        return $this->getHomeNode()->getChildren()->first() ?: $this->fail('Home child node is missing.');
    }

    private function getChildPath(): string
    {
        $source = $this->getChildNode()->getNodeSources()->first() ?: $this->fail('Home child source is missing.');

        return self::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
        ]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
