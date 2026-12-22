<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Console\AppInstallCommand;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Importer\AttributeImporter;
use RZ\Roadiz\CoreBundle\Importer\GroupsImporter;
use RZ\Roadiz\CoreBundle\Importer\SettingsImporter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Importing groups from the back-office may only grant roles the importing
 * user already holds (super-admins excepted). Console imports are unrestricted, except that they never make the
 * members of an existing group superadmins.
 */
final class GroupImportTest extends WebTestCase
{
    public function testImportIsRejectedWhenAnyRoleIsNotGranted(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $client->loginUser($this->createUser([], $group), 'main');
        $newGroupName = 'group-import-new-'.uniqid();

        $this->submitImport($client, [
            ['name' => $newGroupName, 'roles' => ['ROLE_BACKEND_USER']],
            ['name' => strtolower($group->getName()), 'roles' => ['ROLE_ACCESS_GROUPS', 'ROLE_SUPERADMIN']],
            ['name' => $group->getName(), 'roles' => ['x' => 'ROLE_ACCESS_SETTINGS']],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#import-group-form', 'ROLE_SUPERADMIN');
        self::assertSelectorTextContains('#import-group-form', 'ROLE_ACCESS_SETTINGS');
        self::assertSelectorTextNotContains('#import-group-form', 'ROLE_ACCESS_GROUPS');

        $em = $this->em();
        $em->clear();
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS'], $em->find(Group::class, $group->getId())?->getRoles());
        self::assertNull($em->getRepository(Group::class)->findOneByName($newGroupName));
    }

    public function testImportIsAcceptedWhenEveryRoleIsGranted(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']);
        $client->loginUser($this->createUser(['ROLE_ACCESS_NODES'], $group), 'main');
        $newGroupName = 'group-import-new-'.uniqid();

        $this->submitImport($client, [
            ['name' => $newGroupName, 'roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_PREVIEW']],
        ]);

        self::assertResponseRedirects();
        self::assertSame(
            ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_PREVIEW'],
            $this->em()->getRepository(Group::class)->findOneByName($newGroupName)?->getRoles()
        );
    }

    public function testSuperadminCanImportDefaultGroups(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');

        $this->submitImport($client, $this->defaultGroups());

        self::assertResponseRedirects();
        $repository = $this->em()->getRepository(Group::class);
        foreach ($this->defaultGroups() as $default) {
            $roles = $repository->findOneByName($default['name'])?->getRoles() ?? [];
            self::assertSame([], array_diff($default['roles'], $roles), $default['name']);
        }
    }

    public function testAppInstallImportsGroupsWithTheirRoles(): void
    {
        self::bootKernel();
        $groupName = 'group-import-cli-'.uniqid();

        $tester = $this->appInstall([['name' => $groupName, 'roles' => ['ROLE_SUPERADMIN', 'ROLE_ACCESS_NODES_SHARE']]]);

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString('[WARNING]', $tester->getDisplay());
        self::assertSame(
            ['ROLE_SUPERADMIN', 'ROLE_ACCESS_NODES_SHARE'],
            $this->em()->getRepository(Group::class)->findOneByName($groupName)?->getRoles()
        );
    }

    public function testAppInstallWarnsWhenAGroupKeepsItsMembersFromSuperAdmin(): void
    {
        self::bootKernel();
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser([], $group);

        $tester = $this->appInstall([['name' => $group->getName(), 'roles' => ['ROLE_SUPERADMIN', 'ROLE_ACCESS_NODES']]]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('[WARNING]', $tester->getDisplay());
        self::assertStringContainsString('ROLE_SUPERADMIN', $tester->getDisplay());
        $this->em()->clear();
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->em()->find(Group::class, $group->getId())?->getRoles());
    }

    public function testAppInstallGivesSuperAdminToAGroupOfSuperAdmins(): void
    {
        self::bootKernel();
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser(['ROLE_SUPERADMIN'], $group);
        $empty = $this->createGroup(['ROLE_BACKEND_USER']);

        $tester = $this->appInstall([
            ['name' => $group->getName(), 'roles' => ['ROLE_SUPERADMIN']],
            ['name' => $empty->getName(), 'roles' => ['ROLE_SUPERADMIN']],
        ]);

        self::assertStringNotContainsString('[WARNING]', $tester->getDisplay());
        $this->em()->clear();
        foreach ([$group, $empty] as $updated) {
            self::assertSame(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'], $this->em()->find(Group::class, $updated->getId())?->getRoles());
        }
    }

    /**
     * From the back-office, a superadmin decides.
     */
    public function testSuperAdminImportsSuperAdminIntoAnExistingGroup(): void
    {
        $client = self::createClient();
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser([], $group);
        $client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');

        $this->submitImport($client, [['name' => $group->getName(), 'roles' => ['ROLE_SUPERADMIN']]]);

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'], $this->em()->find(Group::class, $group->getId())?->getRoles());
    }

    /**
     * @param list<array{name: string, roles: list<string>}> $groups
     */
    private function appInstall(array $groups): CommandTester
    {
        $container = self::getContainer();
        $filesystem = new Filesystem();
        $projectDir = $filesystem->tempnam(sys_get_temp_dir(), 'group-import-');
        $filesystem->remove($projectDir);
        $groupsFile = $projectDir.'/groups.json';
        $filesystem->dumpFile($groupsFile, (string) json_encode($groups));
        $filesystem->dumpFile($projectDir.'/src/Resources/config.yml', "importFiles:\n    groups:\n        - ".$groupsFile."\n");

        try {
            $tester = new CommandTester(new AppInstallCommand(
                $projectDir,
                $container->get('doctrine'),
                $container->get(SettingsImporter::class),
                $container->get(GroupsImporter::class),
                $container->get(AttributeImporter::class),
            ));
            $tester->execute([]);
        } finally {
            $filesystem->remove($projectDir);
        }

        return $tester;
    }

    /**
     * @param array<mixed> $groups
     */
    private function submitImport(KernelBrowser $client, array $groups): void
    {
        $file = (new Filesystem())->tempnam(sys_get_temp_dir(), 'group-import-', '.json');
        file_put_contents($file, json_encode($groups));

        try {
            $form = $client->request('GET', '/rz-admin/groups/import')->filter('#import-group-form')->form();
            $form['form[group_file]']->upload($file);
            $client->submit($form);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return list<array{name: string, roles: list<string>}>
     */
    private function defaultGroups(): array
    {
        $json = file_get_contents(dirname(__DIR__).'/lib/RoadizCoreBundle/config/fixtures/groups.json');

        return json_decode((string) $json, true);
    }

    /**
     * @param list<string> $roles
     */
    private function createGroup(array $roles): Group
    {
        $group = new Group();
        $group->setName('Group import '.uniqid());
        $group->setRoles($roles);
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
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        if (null !== $group) {
            $user->addGroup($group);
        }
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
