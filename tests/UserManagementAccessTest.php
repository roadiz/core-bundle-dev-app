<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Managing another user (bulk actions, security, roles and groups) requires
 * the actor to hold every role of the target and a node scope at least as
 * wide as the target's one.
 */
final class UserManagementAccessTest extends WebTestCase
{
    private const MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'];

    /**
     * Removal order: users reference chroot nodes and roles.
     */
    private const CLEANUP = [User::class, Node::class, Role::class];

    private KernelBrowser $client;

    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        foreach (self::CLEANUP as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        // Node offspring ids are cached: node ids restart with each test database.
        static::getContainer()->get('cache.app')->clear();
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
        static::getContainer()->get('cache.app')->clear();
        parent::tearDown();
    }

    public function testManagerCannotBulkDisableSuperAdmin(): void
    {
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $this->submitBulk('/rz-admin/users/bulk-disable', 'bulk-disable', [$superAdmin->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($superAdmin)?->isEnabled());
    }

    public function testManagerCannotBulkDeleteSuperAdmin(): void
    {
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $this->submitBulk('/rz-admin/users/bulk-delete', 'bulk-delete', [$superAdmin->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->reload($superAdmin));
    }

    public function testManagerCannotChangeSuperAdminSecurityRolesOrGroups(): void
    {
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');
        $id = $superAdmin->getId();
        $roleId = $this->role('ROLE_BACKEND_USER')->getId();

        foreach ([
            '/rz-admin/users/edit/'.$id.'/security',
            '/rz-admin/users/edit/'.$id.'/roles',
            '/rz-admin/users/edit/'.$id.'/roles/'.$roleId.'/remove',
            '/rz-admin/users/edit/'.$id.'/groups',
        ] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testManagerCannotEditUserHoldingRoleItLacks(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().'/security');
        self::assertResponseStatusCodeSame(403);
    }

    public function testChrootedManagerCannotEditUnchrootedUserWithSameRoles(): void
    {
        $target = $this->createUser(self::MANAGER_ROLES);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $this->createNode()), 'main');

        $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseStatusCodeSame(403);

        $this->submitBulk('/rz-admin/users/bulk-disable', 'bulk-disable', [$target->getId()]);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($target)?->isEnabled());
    }

    public function testManagerKeepsManagingUsersWithinItsRolesAndScope(): void
    {
        $chroot = $this->createNode();
        $target = $this->createUser(['ROLE_BACKEND_USER'], $this->createNode($chroot));
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $chroot), 'main');

        foreach (['', '/security', '/roles', '/groups'] as $suffix) {
            $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().$suffix);
            self::assertResponseIsSuccessful($suffix);
        }

        $this->submitBulk('/rz-admin/users/bulk-disable', 'bulk-disable', [$target->getId()]);
        self::assertResponseRedirects();
        self::assertFalse($this->reload($target)?->isEnabled());
    }

    public function testChrootedManagerCreatesUsersInsideItsChroot(): void
    {
        $chroot = $this->createNode();
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $chroot), 'main');

        $created = $this->submitAddForm();

        self::assertSame($chroot->getId(), $created->getChroot()?->getId());
    }

    public function testChrootedManagerCannotSetNewUserPassword(): void
    {
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $this->createNode()), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/add');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name^="add_user[plainPassword]"]'));

        // A forged password is not accepted either: the new account goes through the invitation.
        $token = $crawler->filter('input[name="add_user[_token]"]')->attr('value');
        $username = 'user-management-'.uniqid().'@test.test';
        $this->client->request('POST', '/rz-admin/users/add', ['add_user' => [
            'email' => $username,
            'username' => $username,
            'plainPassword' => ['first' => 'forged-password', 'second' => 'forged-password'],
            '_token' => $token,
        ]]);
        $user = $this->findCreatedUser($username);
        self::assertTrue(null === $user || null !== $user->getConfirmationToken());
    }

    public function testUnchrootedManagerStillCreatesUnchrootedUsersWithPassword(): void
    {
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $created = $this->submitAddForm(['add_user[plainPassword][first]' => 'Kv7#pQ2!wZr9xLm4', 'add_user[plainPassword][second]' => 'Kv7#pQ2!wZr9xLm4']);

        self::assertNull($created->getChroot());
        self::assertNull($created->getConfirmationToken());
        self::assertNotSame('', $created->getPassword());
    }

    public function testChrootedSuperAdminCreatesUnchrootedUsersWithPassword(): void
    {
        // A super admin inherits existing roles only: make sure the user management role exists.
        $this->role('ROLE_ACCESS_USERS');
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER'], $this->createNode()), 'main');

        $created = $this->submitAddForm(['add_user[plainPassword][first]' => 'Kv7#pQ2!wZr9xLm4', 'add_user[plainPassword][second]' => 'Kv7#pQ2!wZr9xLm4']);

        self::assertNull($created->getChroot());
        self::assertNull($created->getConfirmationToken());
    }

    public function testChrootedManagerCannotSetOtherUserPassword(): void
    {
        $chroot = $this->createNode();
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $chroot), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name^="user[plainPassword]"]'));

        // A forged password is not accepted either.
        $this->client->request('POST', '/rz-admin/users/edit/'.$target->getId(), ['user' => [
            'email' => $target->getEmail(),
            'username' => $target->getUsername(),
            'plainPassword' => ['first' => 'Kv7#pQ2!wZr9xLm4', 'second' => 'Kv7#pQ2!wZr9xLm4'],
            '_token' => $crawler->filter('input[name="user[_token]"]')->attr('value'),
        ]]);
        self::assertSame('not-used', $this->reload($target)?->getPassword());
    }

    public function testManagersKeepSettingPasswordsTheyAreAllowedTo(): void
    {
        // An unchrooted manager sets another user's password.
        $target = $this->createUser(['ROLE_BACKEND_USER']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form#edit-user-form')->form([
            'user[plainPassword][first]' => 'Kv7#pQ2!wZr9xLm4',
            'user[plainPassword][second]' => 'Kv7#pQ2!wZr9xLm4',
        ]));
        self::assertResponseRedirects();
        self::assertNotSame('not-used', $this->reload($target)?->getPassword());

        // A chrooted manager still changes its own password.
        $manager = $this->createUser(self::MANAGER_ROLES, $this->createNode());
        $this->client->loginUser($manager, 'main');
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$manager->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('input[name^="user[plainPassword]"]'));
    }

    public function testChrootedManagerCannotChangeOtherUserEmail(): void
    {
        $chroot = $this->createNode();
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $chroot), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();

        // Its password reset would be sent to the new email.
        $this->client->request('POST', '/rz-admin/users/edit/'.$target->getId(), ['user' => [
            'email' => 'forged-'.uniqid().'@test.test',
            'username' => $target->getUsername(),
            '_token' => $crawler->filter('input[name="user[_token]"]')->attr('value'),
        ]]);
        self::assertSame($target->getEmail(), $this->reload($target)?->getEmail());
        self::assertCount(1, $crawler->filter('input[name="user[email]"][disabled]'));
    }

    public function testChrootedManagerCannotChangeOtherUserUsername(): void
    {
        $chroot = $this->createNode();
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $manager = $this->createUser(self::MANAGER_ROLES, $chroot);
        $this->client->loginUser($manager, 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();

        // The username is looked up before the email at login (OpenID identifier claim included).
        $this->client->request('POST', '/rz-admin/users/edit/'.$target->getId(), ['user' => [
            'email' => $target->getEmail(),
            'username' => $manager->getEmail(),
            '_token' => $crawler->filter('input[name="user[_token]"]')->attr('value'),
        ]]);
        self::assertSame($target->getUsername(), $this->reload($target)?->getUsername());
        self::assertCount(1, $crawler->filter('input[name="user[username]"][disabled]'));
    }

    public function testManagersKeepChangingEmailsTheyAreAllowedTo(): void
    {
        // A chrooted manager still changes its own email, with its current password.
        $manager = $this->createUser(self::MANAGER_ROLES, $this->createNode());
        $manager->setPassword(password_hash('Current-password-42', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em()->flush();
        $this->client->loginUser($manager, 'main');
        $this->assertEditFormChangesEmail($manager, ['user[currentPassword]' => 'Current-password-42']);

        // An unchrooted manager changes another user's email.
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');
        $this->assertEditFormChangesEmail($this->createUser(['ROLE_BACKEND_USER']));
    }

    public function testOtherUserWithManagerUsernameAsEmailIsNotOwnUser(): void
    {
        $chroot = $this->createNode();
        $manager = $this->createUser(self::MANAGER_ROLES, $chroot);
        $manager->setEmail('manager-'.uniqid().'@test.test');
        $this->em()->flush();
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $target->setEmail($manager->getUsername());
        $this->em()->flush();
        $this->client->loginUser($manager, 'main');

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name^="user[plainPassword]"]'));

        // A forged password is not accepted either.
        $this->client->request('POST', '/rz-admin/users/edit/'.$target->getId(), ['user' => [
            'email' => $target->getEmail(),
            'username' => $target->getUsername(),
            'plainPassword' => ['first' => 'Kv7#pQ2!wZr9xLm4', 'second' => 'Kv7#pQ2!wZr9xLm4'],
            '_token' => $crawler->filter('input[name="user[_token]"]')->attr('value'),
        ]]);
        self::assertSame('not-used', $this->reload($target)?->getPassword());
    }

    /**
     * The security form is saved untouched as the back-office drawer does (initial ids, then explorer
     * list by ids, then one hidden input per listed item id): a chroot in the trash is kept.
     */
    public function testUntouchedSecurityFormKeepsChrootInTrash(): void
    {
        $chroot = $this->createNode();
        $chroot->setStatus(NodeStatus::DELETED);
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        // Only a superadmin edits chroots; roles are entities, so the superadmin only inherits the roles stored in database.
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN', ...self::MANAGER_ROLES, 'ROLE_ACCESS_NODES']), 'main');

        $uri = '/rz-admin/users/edit/'.$target->getId().'/security';
        $crawler = $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $drawer = $crawler->filter('div.drawer-widget.entity-node');
        self::assertCount(1, $drawer);
        $initialIds = json_decode((string) $drawer->attr('data-initial-items'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([$chroot->getId()], $initialIds);

        $this->client->request('GET', '/rz-admin/ajax/nodes/list', ['ids' => $initialIds], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $items = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['items'];
        // DrawerItem renders a hidden input only for items with an id.
        $submittedIds = array_values(array_filter(array_column($items, 'id')));

        $form = $crawler->filter('form#edit-user-form')->form();
        $values = $form->getPhpValues();
        foreach ($submittedIds as $index => $id) {
            parse_str($drawer->attr('name').'['.$index.']='.$id, $input);
            $values = array_replace_recursive($values, $input);
        }
        $this->client->request('POST', $uri, $values);
        self::assertResponseRedirects();

        self::assertSame($chroot->getId(), $this->reload($target)?->getChroot()?->getId());
    }

    /**
     * @param array<string, string> $values
     */
    private function assertEditFormChangesEmail(User $user, array $values = []): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$user->getId());
        self::assertResponseIsSuccessful();
        $email = 'changed-'.uniqid().'@test.test';
        $this->client->submit($crawler->filter('form#edit-user-form')->form([...$values, 'user[email]' => $email]));
        self::assertResponseRedirects();
        self::assertSame($email, $this->reload($user)?->getEmail());
    }

    /**
     * @param array<string, string> $values
     */
    private function submitAddForm(array $values = []): User
    {
        $crawler = $this->client->request('GET', '/rz-admin/users/add');
        self::assertResponseIsSuccessful();
        $username = 'user-management-'.uniqid().'@test.test';
        $form = $crawler->filter('form#add-user-form')->form([
            'add_user[email]' => $username,
            'add_user[username]' => $username,
            ...$values,
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects();

        $user = $this->findCreatedUser($username);
        self::assertNotNull($user);

        return $user;
    }

    private function findCreatedUser(string $username): ?User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    /**
     * @param array<int|string> $ids
     */
    private function submitBulk(string $path, string $formName, array $ids): void
    {
        // The listing renders every bulk form, with the CSRF token shared by its confirmation form.
        $crawler = $this->client->request('GET', '/rz-admin/users');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter(sprintf('input[name="%s[_token]"]', $formName))->attr('value');
        $this->client->request('POST', $path, [$formName => ['id' => json_encode($ids), '_token' => $token]]);
    }

    private function reload(User $user): ?User
    {
        $this->em()->clear();

        return $this->em()->find(User::class, $user->getId());
    }

    private function role(string $name): Role
    {
        return $this->em()->getRepository(Role::class)->findOneByName($name);
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('user-management-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->role($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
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
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
