<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ROLE_ALLOWED_TO_SWITCH impersonates users who hold no more than the current user (UserVoter::IMPERSONATE).
 */
final class UserImpersonationTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $this->em()->find($class, $id);
            if (null !== $entity) {
                $this->em()->remove($entity);
                $this->em()->flush();
            }
        }

        parent::tearDown();
    }

    public function testStrongerAccountsAreRefused(): void
    {
        $actor = $this->createUser(['ROLE_ALLOWED_TO_SWITCH', 'ROLE_ACCESS_USERS']);
        $weaker = $this->createUser([]);
        $this->client->loginUser($actor, 'main');

        foreach ([['ROLE_SUPERADMIN'], ['ROLE_ACCESS_SETTINGS']] as $roles) {
            $stronger = $this->createUser($roles);
            $this->client->request('GET', '/rz-admin?_su='.$stronger->getUsername());
            self::assertResponseStatusCodeSame(403);
            self::assertSame($actor->getUsername(), $this->currentUsername());
        }

        $this->client->request('GET', '/rz-admin?_su='.$weaker->getUsername());
        self::assertResponseRedirects();
        self::assertSame($weaker->getUsername(), $this->currentUsername());

        // From one user to another, the rights are those of the original user.
        $this->client->request('GET', '/rz-admin?_su='.$this->createUser(['ROLE_ACCESS_USERS'])->getUsername());
        self::assertResponseRedirects();
        $this->client->request('GET', '/rz-admin?_su=_exit');
        self::assertResponseRedirects();
        self::assertSame($actor->getUsername(), $this->currentUsername());
    }

    public function testAccountsOutsideTheChrootAreRefused(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createUser([], $this->createNode($chroot));
        $this->client->loginUser($this->createUser(['ROLE_ALLOWED_TO_SWITCH', 'ROLE_ACCESS_USERS'], $chroot), 'main');

        foreach ([$this->createUser([]), $this->createUser([], $this->createNode())] as $outside) {
            $this->client->request('GET', '/rz-admin?_su='.$outside->getUsername());
            self::assertResponseStatusCodeSame(403);
        }

        $this->client->request('GET', '/rz-admin?_su='.$inside->getUsername());
        self::assertResponseRedirects();
        self::assertSame($inside->getUsername(), $this->currentUsername());
    }

    /**
     * An impersonation started before the target got more roles is always left.
     */
    public function testLeavingAlwaysWorks(): void
    {
        $actor = $this->createUser(['ROLE_ALLOWED_TO_SWITCH']);
        $target = $this->createUser([]);
        $this->client->loginUser($actor, 'main');
        $this->client->request('GET', '/rz-admin?_su='.$target->getUsername());
        self::assertResponseRedirects();
        $this->em()->getConnection()->executeStatement('UPDATE users SET user_roles = ? WHERE id = ?', ['["ROLE_BACKEND_USER","ROLE_ACCESS_SETTINGS"]', $target->getId()]);

        $this->client->request('GET', '/rz-admin?_su=_exit');

        self::assertResponseRedirects();
        self::assertSame($actor->getUsername(), $this->currentUsername());
    }

    public function testSuperAdminImpersonatesAnyone(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $other = $this->createUser(['ROLE_SUPERADMIN']);

        $this->client->request('GET', '/rz-admin?_su='.$other->getUsername());

        self::assertResponseRedirects();
        self::assertSame($other->getUsername(), $this->currentUsername());
    }

    /**
     * The user list only offers to impersonate the users the current one may impersonate.
     */
    public function testUserListOnlyOffersAllowedTargets(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ALLOWED_TO_SWITCH', 'ROLE_ACCESS_USERS']), 'main');
        foreach ([[[], 1], [['ROLE_ACCESS_SETTINGS'], 0]] as [$roles, $links]) {
            $user = $this->createUser($roles);
            $crawler = $this->client->request('GET', '/rz-admin/users?search='.$user->getUsername());
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($user->getUsername(), $crawler->filter('table')->text());
            self::assertCount($links, $crawler->filter('a[href*="_su='.$user->getUsername().'"]'));
        }
    }

    private function currentUsername(): ?string
    {
        $session = $this->client->getRequest()->getSession();
        $token = unserialize($session->get('_security_main'));

        return $token->getUserIdentifier();
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('impersonate-'.bin2hex(random_bytes(5)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function createNode(?Node $parent = null): Node
    {
        $container = self::getContainer();
        $node = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $container->get(NodeTypes::class)->get('Page') ?? self::fail('Node type is missing.'),
            translation: $container->get(TranslationRepository::class)->findDefault() ?? self::fail('Default translation is missing.'),
            parent: $parent,
        )->getNode();
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
