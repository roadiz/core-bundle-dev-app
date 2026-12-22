<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\OpenId\Authentication\Provider\SettingsRoleStrategy;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The value of the "openid_default_roles" setting grants roles: only superadmins create, edit, rename, delete or import
 * it. Managers of settings keep reading it and changing the other ones.
 */
final class SettingGrantingRolesTest extends WebTestCase
{
    private const NAME = SettingsRoleStrategy::SETTING_NAME;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->removeSettings();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeSettings();
        parent::tearDown();
    }

    public function testManagersOnlyReadIt(): void
    {
        $setting = $this->createSetting(self::NAME);
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $crawler = $this->client->request('GET', '/rz-admin/settings?search=' . self::NAME);
        self::assertResponseIsSuccessful();
        $input = $crawler->filter('input[name="' . self::NAME . '[value]"]');
        self::assertSame('ROLE_BACKEND_USER', $input->attr('value'));
        self::assertNotNull($input->attr('disabled'));
        $values = $crawler->filter('form[name="' . self::NAME . '"]')->form()->getPhpValues();
        $values[self::NAME]['value'] = 'ROLE_ACCESS_USERS';
        foreach (['/rz-admin/settings?search=' . self::NAME, '/rz-admin/settings/edit/' . $setting->getId(), '/rz-admin/settings/delete/' . $setting->getId()] as $uri) {
            $this->client->request('POST', $uri, $values);
            self::assertResponseStatusCodeSame(403, $uri);
        }
        self::assertSame('ROLE_BACKEND_USER', $this->storedValue(self::NAME));
    }

    public function testManagersNeverCreateRenameNorImportIt(): void
    {
        $other = $this->createSetting('granting_roles_test');
        $this->login(['ROLE_ACCESS_SETTINGS']);

        // The name is normalized when it is saved.
        $form = $this->client->request('GET', '/rz-admin/settings/add')->filter('form')->reduce($this->isSettingForm(...))->form();
        $this->client->submit($form, ['setting[name]' => 'OpenID default-roles', 'setting[value]' => 'ROLE_ACCESS_USERS']);
        self::assertResponseStatusCodeSame(403);

        $form = $this->client->request('GET', '/rz-admin/settings/edit/' . $other->getId())->filter('form')->reduce($this->isSettingForm(...))->form();
        $this->client->submit($form, ['setting[name]' => self::NAME]);
        self::assertResponseStatusCodeSame(403);

        $this->import([['name' => 'granting_roles_test', 'description' => 'imported'], ['name' => 'OpenID default-roles']]);
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->storedValue(self::NAME));
        self::assertSame('', (string) $this->storedValue('granting_roles_test', 'description'));
    }

    public function testManagersNeverImportItWithoutItsName(): void
    {
        $setting = $this->createSetting(self::NAME);
        $this->login(['ROLE_ACCESS_SETTINGS']);

        foreach (
            [
                ['id' => $setting->getId(), 'value' => 'ROLE_ACCESS_USERS'],
                ['name' => "openid\u{1}_default_roles", 'value' => 'ROLE_ACCESS_USERS'],
                ['name' => 'granting_roles_test', 'setting_group' => [
                    'name' => 'granting_roles_group',
                    'settings' => [['name' => self::NAME, 'value' => 'ROLE_ACCESS_USERS']],
                ]],
            ] as $entry
        ) {
            $this->import([$entry]);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('ROLE_BACKEND_USER', $this->storedValue(self::NAME));
        }
    }

    public function testManagersKeepChangingOtherSettings(): void
    {
        $other = $this->createSetting('granting_roles_test');
        $this->login(['ROLE_ACCESS_SETTINGS']);

        $form = $this->client->request('GET', '/rz-admin/settings?search=granting_roles_test')->filter('form[name="granting_roles_test"]')->form();
        $this->client->submit($form, ['granting_roles_test[value]' => 'listed']);
        self::assertResponseRedirects();
        self::assertSame('listed', $this->storedValue('granting_roles_test'));

        $this->import([['name' => 'granting_roles_test', 'description' => 'imported', 'setting_group' => ['name' => 'granting_roles_group']]]);
        self::assertResponseRedirects();
        self::assertSame('imported', $this->storedValue('granting_roles_test', 'description'));

        $this->client->submit($this->client->request('GET', '/rz-admin/settings/delete/' . $other->getId())->filter('#main-content form')->form());
        self::assertResponseRedirects();
        self::assertFalse($this->storedValue('granting_roles_test'));
    }

    public function testSuperAdminsChangeIt(): void
    {
        $this->login(['ROLE_SUPERADMIN']);
        $this->import([['name' => self::NAME]]);
        self::assertResponseRedirects();

        $form = $this->client->request('GET', '/rz-admin/settings?search=' . self::NAME)->filter('form[name="' . self::NAME . '"]')->form();
        $this->client->submit($form, [self::NAME . '[value]' => 'ROLE_ACCESS_TAGS']);
        self::assertResponseRedirects();
        self::assertSame('ROLE_ACCESS_TAGS', $this->storedValue(self::NAME));

        $id = $this->em()->getRepository(Setting::class)->findOneBy(['name' => self::NAME])?->getId();
        $this->client->submit($this->client->request('GET', '/rz-admin/settings/delete/' . $id)->filter('#main-content form')->form());
        self::assertResponseRedirects();
        self::assertFalse($this->storedValue(self::NAME));
    }

    private function isSettingForm(Crawler $form): bool
    {
        return $form->filter('[name="setting[name]"]')->count() > 0;
    }

    /**
     * @param list<array<string, mixed>> $settings
     */
    private function import(array $settings): void
    {
        $file = (new Filesystem())->tempnam(sys_get_temp_dir(), 'settings-', '.json');
        file_put_contents($file, json_encode($settings));
        try {
            $form = $this->client->request('GET', '/rz-admin/settings/import')->filter('form[name="form"]')->form();
            $form['form[setting_file]']->upload($file);
            $this->client->submit($form);
        } finally {
            unlink($file);
        }
    }

    private function createSetting(string $name): Setting
    {
        $setting = (new Setting())->setName($name)->setValue('ROLE_BACKEND_USER');
        $this->em()->persist($setting);
        $this->em()->flush();

        return $setting;
    }

    private function storedValue(string $name, string $column = 'value'): string|false|null
    {
        return $this->em()->getConnection()->fetchOne('SELECT ' . $column . ' FROM settings WHERE name = ?', [$name]);
    }

    private function removeSettings(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM settings WHERE name IN (?, ?)', [self::NAME, 'granting_roles_test']);
        $this->em()->getConnection()->executeStatement('DELETE FROM settings_groups WHERE name = ?', ['granting_roles_group']);
        $this->em()->getConnection()->executeStatement('DELETE FROM users WHERE username LIKE ?', ['granting-roles-%']);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername('granting-roles-' . uniqid() . '@example.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $roleRepository = $this->em()->getRepository(Role::class);
        foreach (['ROLE_BACKEND_USER', ...$roles] as $role) {
            $user->addRoleEntity($roleRepository->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
