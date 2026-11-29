<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Console\AppInstallCommand;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Importer\AttributeImporter;
use RZ\Roadiz\CoreBundle\Importer\GroupsImporter;
use RZ\Roadiz\CoreBundle\Importer\NodeTypesImporter;
use RZ\Roadiz\CoreBundle\Importer\RolesImporter;
use RZ\Roadiz\CoreBundle\Importer\SettingsImporter;
use RZ\Roadiz\CoreBundle\Importer\TagsImporter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Importing groups (or roles attached to groups) from the back-office may only grant
 * roles the importing user already holds (super-admins excepted), and may not reach
 * other entities (users, nested groups) through the JMS deserialization. Console
 * imports are unrestricted.
 */
final class GroupImportTest extends WebTestCase
{
    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    /**
     * @var array<int, string>
     */
    private array $roleNames = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach ([User::class, Group::class, Role::class] as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        foreach ($this->em()->getRepository(Role::class)->findAll() as $role) {
            $this->roleNames[(int) $role->getId()] = $role->getRole();
        }
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Users first (they own the user/group link), then groups (they own the group/role link), then roles.
        foreach ([User::class, Group::class, Role::class] as $class) {
            foreach (array_diff($this->ids($class), $this->existingIds[$class]) as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                }
            }
            $em->flush();
        }
        // A JMS import writes role names as given (no normalization): restore existing names.
        foreach ($this->roleNames as $id => $name) {
            $em->createQuery('UPDATE ' . Role::class . ' r SET r.name = :name WHERE r.id = :id')
                ->execute(['name' => $name, 'id' => $id]);
        }
        parent::tearDown();
    }

    public function testImportIsRejectedWhenAnyRoleIsNotGranted(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $client->loginUser($this->createUser([], $group), 'main');
        $newGroupName = 'group-import-new-' . uniqid();

        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', [
            ['name' => $newGroupName, 'role_entities' => [['name' => 'ROLE_BACKEND_USER']]],
            [
                'name' => $group->getName(),
                'role_entities' => [['name' => 'ROLE_ACCESS_GROUPS'], ['name' => 'ROLE_SUPERADMIN']],
            ],
            ['name' => $group->getName(), 'roles' => ['x' => 'role_access_settings']],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import-group-form', 'ROLE_SUPERADMIN');
        self::assertSelectorTextContains('#import-group-form', 'ROLE_ACCESS_SETTINGS');
        self::assertSelectorTextNotContains('#import-group-form', 'ROLE_ACCESS_GROUPS');

        $em = $this->em();
        $em->clear();
        self::assertEqualsCanonicalizing(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS'],
            $em->find(Group::class, $group->getId())?->getRoles()
        );
        self::assertNull($em->getRepository(Group::class)->findOneByName($newGroupName));
    }

    public function testImportIsAcceptedWhenEveryRoleIsGranted(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $client->loginUser($this->createUser(['ROLE_ACCESS_NODES'], $group), 'main');
        $newGroupName = 'group-import-new-' . uniqid();

        // Same shape as the group export.
        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', [[
            'name' => $newGroupName,
            'role_entities' => [['name' => 'ROLE_BACKEND_USER'], ['name' => 'ROLE_ACCESS_NODES']],
            'roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'],
        ]]);

        self::assertResponseRedirects();
        $em = $this->em();
        $em->clear();
        self::assertEqualsCanonicalizing(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'],
            $em->getRepository(Group::class)->findOneByName($newGroupName)?->getRoles()
        );
    }

    public function testGroupImportCannotChangeUsers(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $adminGroup = $this->createGroup(['ROLE_SUPERADMIN']);
        $user = $this->createUser([], $group);
        $victim = $this->createUser([]);
        $victimEmail = $victim->getEmail();
        $client->loginUser($user, 'main');

        // Every role is granted: only the nested users carry the escalation.
        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', [[
            'name' => $group->getName(),
            'role_entities' => [['name' => 'ROLE_BACKEND_USER'], ['name' => 'ROLE_ACCESS_GROUPS']],
            'users' => [
                ['id' => $victim->getId(), 'email' => 'group-import-pwned-' . uniqid() . '@test.test'],
                ['id' => $user->getId(), 'groups' => [['name' => $adminGroup->getName()]]],
            ],
        ]]);

        self::assertResponseIsSuccessful();
        $em = $this->em();
        $em->clear();
        self::assertSame($victimEmail, $em->find(User::class, $victim->getId())?->getEmail());
        self::assertSame(
            [$group->getName()],
            $em->find(User::class, $user->getId())?->getGroups()->map(fn (Group $g) => $g->getName())->toArray()
        );
    }

    public function testSuperadminCanImportDefaultGroupRoles(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS', 'ROLE_SUPERADMIN']), 'main');
        $suffix = ' ' . uniqid();
        $defaults = $this->defaultGroups();

        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', array_map(
            fn (string $name) => [
                'name' => $name . $suffix,
                'role_entities' => array_map(fn (string $role) => ['name' => $role], $defaults[$name]),
                'roles' => $defaults[$name],
            ],
            array_keys($defaults)
        ));

        self::assertResponseRedirects();
        $em = $this->em();
        $em->clear();
        $repository = $em->getRepository(Group::class);
        foreach ($defaults as $name => $roles) {
            self::assertEqualsCanonicalizing($roles, $repository->findOneByName($name . $suffix)?->getRoles(), $name);
        }
    }

    public function testRoleImportIsRejectedWhenAttachingANotGrantedRoleToAGroup(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');

        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [
            ['name' => 'ROLE_ACCESS_ROLES', 'groups' => [['name' => $group->getName()]]],
            ['name' => 'role_superadmin', 'groups' => [['name' => $group->getName()]]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('article.content form', 'ROLE_SUPERADMIN');
        self::assertSelectorTextNotContains('article.content form', 'ROLE_ACCESS_ROLES');

        $em = $this->em();
        $em->clear();
        self::assertEqualsCanonicalizing(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES'],
            $em->find(Group::class, $group->getId())?->getRoles()
        );
    }

    public function testRoleImportCannotAttachRolesThroughNestedGroups(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');

        // The attached role is granted: only the nested group carries the escalation.
        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [[
            'name' => 'ROLE_ACCESS_ROLES',
            'groups' => [[
                'name' => $group->getName(),
                'role_entities' => [['name' => 'ROLE_BACKEND_USER'], ['name' => 'ROLE_SUPERADMIN']],
            ]],
        ]]);

        self::assertResponseIsSuccessful();
        $em = $this->em();
        $em->clear();
        self::assertEqualsCanonicalizing(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES'],
            $em->find(Group::class, $group->getId())?->getRoles()
        );
    }

    public function testRoleImportRejectsNotNormalizedRoleNames(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');

        // Granted and attached to no group, but JMS would rename the existing role as written.
        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [
            ['name' => 'role_access_roles'],
        ]);

        self::assertResponseIsSuccessful();
        // Name as stored (the column collation is case-insensitive).
        self::assertSame(
            'ROLE_ACCESS_ROLES',
            $this->em()->getConnection()->fetchOne('SELECT name FROM roles WHERE name = ?', ['ROLE_ACCESS_ROLES'])
        );
    }

    public function testRoleImportIsAcceptedForGrantedOrUnattachedRoles(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');
        $newGroupName = 'group-import-new-' . uniqid();

        // Same shape as the role export.
        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [
            ['name' => 'ROLE_ACCESS_ROLES', 'groups' => [['name' => $newGroupName]], 'class_name' => 'role-access-roles'],
            ['name' => 'ROLE_GROUP_IMPORT_TEST'],
        ]);

        self::assertResponseRedirects();
        $em = $this->em();
        $em->clear();
        self::assertSame(['ROLE_ACCESS_ROLES'], $em->getRepository(Group::class)->findOneByName($newGroupName)?->getRoles());
        self::assertNotNull($em->getRepository(Role::class)->findOneBy(['name' => 'ROLE_GROUP_IMPORT_TEST']));
    }

    public function testAppInstallImportsGroupsWithTheirRoles(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $filesystem = new Filesystem();
        $projectDir = $filesystem->tempnam(sys_get_temp_dir(), 'group-import-');
        $filesystem->remove($projectDir);
        $groupName = 'group-import-cli-' . uniqid();
        $groupsFile = $projectDir . '/groups.json';
        $filesystem->dumpFile($groupsFile, (string) json_encode([
            ['name' => $groupName, 'role_entities' => [['name' => 'ROLE_SUPERADMIN'], ['name' => 'ROLE_ALLOWED_TO_SWITCH']]],
        ]));
        $filesystem->dumpFile(
            $projectDir . '/src/Resources/config.yml',
            "importFiles:\n    groups:\n        - " . $groupsFile . "\n"
        );

        try {
            $tester = new CommandTester(new AppInstallCommand(
                $projectDir,
                $container->get('doctrine'),
                $container->get(NodeTypesImporter::class),
                $container->get(TagsImporter::class),
                $container->get(SettingsImporter::class),
                $container->get(RolesImporter::class),
                $container->get(GroupsImporter::class),
                $container->get(AttributeImporter::class),
            ));
            $tester->execute([]);
        } finally {
            $filesystem->remove($projectDir);
        }

        $tester->assertCommandIsSuccessful();
        $em = $this->em();
        $em->clear();
        self::assertEqualsCanonicalizing(
            ['ROLE_SUPERADMIN', 'ROLE_ALLOWED_TO_SWITCH'],
            $em->getRepository(Group::class)->findOneByName($groupName)?->getRoles()
        );
    }

    /**
     * @param array<mixed> $data
     */
    private function submitImport(KernelBrowser $client, string $uri, string $field, array $data): void
    {
        $file = (new Filesystem())->tempnam(sys_get_temp_dir(), 'group-import-', '.json');
        file_put_contents($file, json_encode($data));

        try {
            $form = $client->request('GET', $uri)->filter('article.content form')->form();
            $form['form[' . $field . ']']->upload($file);
            $client->submit($form);
        } finally {
            unlink($file);
        }
    }

    /**
     * Default group roles, as attached by the roles fixture.
     *
     * @return array<string, list<string>>
     */
    private function defaultGroups(): array
    {
        $json = file_get_contents(dirname(__DIR__) . '/lib/RoadizCoreBundle/config/fixtures/roles.json');
        $groups = [];
        foreach (json_decode((string) $json, true) as $role) {
            foreach ($role['groups'] ?? [] as $group) {
                $groups[$group['name']][] = $role['name'];
            }
        }

        return $groups;
    }

    /**
     * @param list<string> $roles
     */
    private function createGroup(array $roles): Group
    {
        $group = new Group();
        $group->setName('Group import ' . uniqid());
        foreach ($roles as $role) {
            $group->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $this->em()->persist($group);
        $this->em()->flush();

        return $group;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Group $group = null): User
    {
        $user = new User();
        $user->setUsername('group-import-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        if (null !== $group) {
            $user->addGroup($group);
        }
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
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
