<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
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
        // Node offspring ids are cached.
        $this->clearAppCache();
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

        foreach (
            [
                '/rz-admin/users/edit/' . $id . '/security',
                '/rz-admin/users/edit/' . $id . '/roles',
                '/rz-admin/users/edit/' . $id . '/roles/' . $roleId . '/remove',
                '/rz-admin/users/edit/' . $id . '/groups',
            ] as $url
        ) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testManagerCannotEditUserHoldingRoleItLacks(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/users/edit/' . $target->getId());
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/rz-admin/users/edit/' . $target->getId() . '/security');
        self::assertResponseStatusCodeSame(403);

        $this->submitBulk('/rz-admin/users/bulk-disable', 'bulk-disable', [$target->getId()]);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($target)?->isEnabled());
    }

    public function testChrootedManagerCannotEditUnchrootedUserWithSameRoles(): void
    {
        $target = $this->createUser(self::MANAGER_ROLES);
        $this->client->loginUser($this->createUser(self::MANAGER_ROLES, $this->createNode()), 'main');

        $this->client->request('GET', '/rz-admin/users/edit/' . $target->getId());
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
            $this->client->request('GET', '/rz-admin/users/edit/' . $target->getId() . $suffix);
            self::assertResponseIsSuccessful($suffix);
        }

        $this->submitBulk('/rz-admin/users/bulk-disable', 'bulk-disable', [$target->getId()]);
        self::assertResponseRedirects();
        self::assertFalse($this->reload($target)?->isEnabled());
    }

    /**
     * The security form is saved untouched as the back-office drawer does (initial ids, then explorer
     * list by ids, then one hidden input per listed item id): a chroot in the trash is kept.
     */
    public function testUntouchedSecurityFormKeepsChrootInTrash(): void
    {
        $chroot = $this->createNode();
        $chroot->setStatus(Node::DELETED);
        $target = $this->createUser(['ROLE_BACKEND_USER'], $chroot);
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER']), 'main');

        $uri = '/rz-admin/users/edit/' . $target->getId() . '/security';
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
            parse_str($drawer->attr('name') . '[' . $index . ']=' . $id, $input);
            $values = array_replace_recursive($values, $input);
        }
        $this->client->request('POST', $uri, $values);
        self::assertResponseRedirects();

        self::assertSame($chroot->getId(), $this->reload($target)?->getChroot()?->getId());
    }

    /**
     * @param array<int|string|null> $ids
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
        $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('user-management-' . uniqid() . '@test.test');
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
        $nodeType = $this->service(NodeTypes::class)->get('Page');
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $this->service(UniqueNodeGenerator::class)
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
