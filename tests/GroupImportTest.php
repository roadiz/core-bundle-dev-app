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
use RZ\Roadiz\CoreBundle\Importer\RolesImporter;
use RZ\Roadiz\CoreBundle\Importer\SettingsImporter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Importing groups (or roles attached to groups) from the back-office may only grant
 * roles the importing user already holds (super-admins excepted). Console imports are
 * unrestricted.
 */
final class GroupImportTest extends WebTestCase
{
    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach ([User::class, Group::class, Role::class] as $class) {
            $this->existingIds[$class] = $this->ids($class);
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
        parent::tearDown();
    }

    public function testImportIsRejectedWhenAnyRoleIsNotGranted(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $client->loginUser($this->createUser([], $group), 'main');
        $newGroupName = 'group-import-new-'.uniqid();

        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', [
            ['name' => $newGroupName, 'roles' => ['ROLE_BACKEND_USER']],
            ['name' => strtolower($group->getName()), 'roles' => ['ROLE_ACCESS_GROUPS', 'ROLE_SUPERADMIN']],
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
        $newGroupName = 'group-import-new-'.uniqid();

        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', [
            ['name' => $newGroupName, 'roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']],
        ]);

        self::assertResponseRedirects();
        self::assertEqualsCanonicalizing(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'],
            $this->em()->getRepository(Group::class)->findOneByName($newGroupName)?->getRoles()
        );
    }

    public function testSuperadminCanImportDefaultGroupRoles(): void
    {
        $client = self::createClient();
        // The test database has no roles fixture: a super-admin only gets the roles stored in database
        // (SuperAdminRoleHierarchyVoter), so the roles needed to reach the import page are given explicitly.
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS', 'ROLE_SUPERADMIN']), 'main');
        $suffix = ' '.uniqid();
        $defaults = $this->defaultGroups();

        $this->submitImport($client, '/rz-admin/groups/import', 'group_file', array_map(
            fn (string $name) => ['name' => $name.$suffix, 'roles' => $defaults[$name]],
            array_keys($defaults)
        ));

        self::assertResponseRedirects();
        $repository = $this->em()->getRepository(Group::class);
        foreach ($defaults as $name => $roles) {
            self::assertEqualsCanonicalizing($roles, $repository->findOneByName($name.$suffix)?->getRoles(), $name);
        }
    }

    public function testRoleImportIsRejectedWhenAttachingANotGrantedRoleToAGroup(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');

        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [
            ['name' => 'ROLE_ACCESS_ROLES', 'groups' => [['name' => $group->getName()]]],
            ['name' => 'ROLE_SUPERADMIN', 'groups' => [$group->getName()]],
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

    public function testRoleImportIsAcceptedForGrantedOrUnattachedRoles(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_ROLES']);
        $client->loginUser($this->createUser([], $group), 'main');
        $newGroupName = 'group-import-new-'.uniqid();

        $this->submitImport($client, '/rz-admin/roles/import', 'role_file', [
            ['name' => 'ROLE_ACCESS_ROLES', 'groups' => [['name' => $newGroupName]]],
            ['name' => 'ROLE_GROUP_IMPORT_TEST'],
        ]);

        self::assertResponseRedirects();
        $em = $this->em();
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
        $groupName = 'group-import-cli-'.uniqid();
        $groupsFile = $projectDir.'/groups.json';
        $filesystem->dumpFile($groupsFile, (string) json_encode([
            ['name' => $groupName, 'roles' => ['ROLE_SUPERADMIN', 'ROLE_ALLOWED_TO_SWITCH']],
        ]));
        $filesystem->dumpFile($projectDir.'/src/Resources/config.yml', "importFiles:\n    groups:\n        - ".$groupsFile."\n");

        try {
            $tester = new CommandTester(new AppInstallCommand(
                $projectDir,
                $container->get('doctrine'),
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
        self::assertEqualsCanonicalizing(
            ['ROLE_SUPERADMIN', 'ROLE_ALLOWED_TO_SWITCH'],
            $this->em()->getRepository(Group::class)->findOneByName($groupName)?->getRoles()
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
            $form['form['.$field.']']->upload($file);
            $client->submit($form);
        } finally {
            unlink($file);
        }
    }

    /**
     * Default group roles, as attached by the roles fixture (on 2.5 groups get their roles from roles.json).
     *
     * @return array<string, list<string>>
     */
    private function defaultGroups(): array
    {
        $json = file_get_contents(dirname(__DIR__).'/lib/RoadizCoreBundle/config/fixtures/roles.json');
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
        $group->setName('Group import '.uniqid());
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
        $user->setUsername('group-import-'.uniqid().'@test.test');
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
