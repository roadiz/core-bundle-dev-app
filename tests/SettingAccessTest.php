<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\RozierBundle\Explorer\Provider\SettingsProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office setting and setting group pages and actions grant and deny access from the settings role:
 * each page keeps the exact roles it required before going through SettingVoter.
 * Hidden settings are listed, edited and deleted like any other setting.
 * Forms go through SettingManager: invalid values are refused, a document value requires the documents role to be
 * uploaded and is kept when no file is sent. Imports are checked first and saved entirely or not at all.
 */
final class SettingAccessTest extends WebTestCase
{
    use DoctrineTrait;

    private const array ROLE_SETS = [
        'backend user only' => [],
        'settings' => ['ROLE_ACCESS_SETTINGS'],
        'nodes' => ['ROLE_ACCESS_NODES'],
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
        $this->token = $this->letters();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Settings and groups created by requests are looked up by name, settings first.
        $created = [];
        foreach ([Setting::class, SettingGroup::class] as $class) {
            foreach ($em->getRepository($class)->findAll() as $entity) {
                if (str_starts_with($entity->getName(), $this->namePrefix())) {
                    $created[] = [$class, (int) $entity->getId()];
                }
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
    public static function pageProvider(): iterable
    {
        yield 'setting list' => ['/rz-admin/settings'];
        yield 'setting list by group' => ['/rz-admin/setting-groups/settings/{group}'];
        yield 'setting add' => ['/rz-admin/settings/add'];
        yield 'setting edit' => ['/rz-admin/settings/edit/{setting}'];
        yield 'hidden setting edit' => ['/rz-admin/settings/edit/{hidden}'];
        yield 'setting delete' => ['/rz-admin/settings/delete/{setting}'];
        yield 'hidden setting delete' => ['/rz-admin/settings/delete/{hidden}'];
        yield 'setting export' => ['/rz-admin/settings/export'];
        yield 'setting export by group' => ['/rz-admin/settings/export/{group}'];
        yield 'setting import' => ['/rz-admin/settings/import'];
        yield 'setting group list' => ['/rz-admin/setting-groups'];
        yield 'setting group add' => ['/rz-admin/setting-groups/add'];
        yield 'setting group edit' => ['/rz-admin/setting-groups/edit/{group}'];
        yield 'setting group delete' => ['/rz-admin/setting-groups/delete/{group}'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromSettingsRoleOnly(string $page): void
    {
        $group = $this->createGroup();
        $url = strtr($page, [
            '{setting}' => (string) $this->createSetting($group)->getId(),
            '{hidden}' => (string) $this->createSetting($group, false)->getId(),
            '{group}' => (string) $group->getId(),
        ]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles) ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testSettingAddIsGrantedFromSettingsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/settings/add');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_add_'.$this->letters();
            $this->client->submit($crawler->filter('#add-setting-form')->form(['setting[name]' => $name]));

            self::assertResponseRedirects('/rz-admin/settings', 302, $label);
            self::assertNotNull($this->findSetting($name), $label);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function visibilityProvider(): iterable
    {
        yield 'visible setting' => [true];
        yield 'hidden setting' => [false];
    }

    /**
     * @dataProvider visibilityProvider
     */
    public function testSettingEditIsGrantedFromSettingsRoleOnly(bool $visible): void
    {
        $setting = $this->createSetting(null, $visible);
        $url = '/rz-admin/settings/edit/'.$setting->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $value = 'edited-'.uniqid();
            $this->client->submit($crawler->filter('#edit-setting-form')->form(['setting[value]' => $value]));

            self::assertResponseRedirects($url, 302, $label);
            self::assertSame($value, $this->findSetting($setting->getName())?->getRawValue(), $label);
        }
    }

    /**
     * @dataProvider visibilityProvider
     */
    public function testSettingDeleteIsGrantedFromSettingsRoleOnly(bool $visible): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $setting = $this->createSetting(null, $visible);
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/settings/delete/'.$setting->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('input[name="form[_token]"]')->closest('form')?->form() ?? self::fail($label));

            self::assertResponseRedirects('/rz-admin/settings', 302, $label);
            self::assertNull($this->findSetting($setting->getName()), $label);
        }
    }

    public function testInlineEditFromGroupListIsGrantedFromSettingsRoleOnly(): void
    {
        $group = $this->createGroup();
        $setting = $this->createSetting($group, false);
        $url = '/rz-admin/setting-groups/settings/'.$group->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $value = 'inline-'.uniqid();
            $form = $crawler->filter('form[name="'.$setting->getName().'"]')->form([$setting->getName().'[value]' => $value]);
            $this->client->xmlHttpRequest('POST', $url, $form->getPhpValues());

            self::assertResponseStatusCodeSame(202, $label);
            self::assertSame($value, $this->findSetting($setting->getName())?->getRawValue(), $label);
        }
    }

    public function testInlineEditFromListIsGrantedFromSettingsRoleOnly(): void
    {
        $setting = $this->createSetting();
        $url = '/rz-admin/settings?search='.$setting->getName();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $value = 'inline-'.uniqid();
            $this->client->submit($crawler->filter('form[name="'.$setting->getName().'"]')->form([$setting->getName().'[value]' => $value]));

            self::assertResponseRedirects('/rz-admin/settings', 302, $label);
            self::assertSame($value, $this->findSetting($setting->getName())?->getRawValue(), $label);
        }
    }

    /**
     * A document setting form has no current file: submitting it without a new file keeps the document.
     */
    public function testDocumentValueIsKeptWithoutNewFile(): void
    {
        $setting = $this->createSetting();
        $setting->setType(FieldType::DOCUMENTS_T)->setValue('424242');
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');

        $url = '/rz-admin/settings/edit/'.$setting->getId();
        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('#edit-setting-form')->form());
        self::assertResponseRedirects($url);
        self::assertSame('424242', $this->findSetting($setting->getName())?->getRawValue(), 'edit page');

        $url = '/rz-admin/settings?search='.$setting->getName();
        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form[name="'.$setting->getName().'"]')->form());
        self::assertResponseRedirects('/rz-admin/settings');
        self::assertSame('424242', $this->findSetting($setting->getName())?->getRawValue(), 'inline edit');

        // The edit page can still remove the document.
        $url = '/rz-admin/settings/edit/'.$setting->getId();
        $form = $this->client->request('GET', $url)->filter('#edit-setting-form')->form();
        $form['setting[removeDocument]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects($url);
        self::assertEmpty($this->findSetting($setting->getName())?->getRawValue(), 'removed document');
    }

    /**
     * A new document value is uploaded as a document: it requires the documents role too.
     */
    public function testDocumentUploadRequiresDocumentsRole(): void
    {
        $setting = $this->createSetting();
        $setting->setType(FieldType::DOCUMENTS_T)->setValue('424242');
        $this->em()->flush();
        $url = '/rz-admin/settings/edit/'.$setting->getId();

        foreach ([
            'settings only' => [['ROLE_ACCESS_SETTINGS'], false],
            'settings and documents' => [['ROLE_ACCESS_SETTINGS', 'ROLE_ACCESS_DOCUMENTS'], true],
        ] as $label => [$roles, $granted]) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            $form = $crawler->filter('#edit-setting-form')->form();
            $file = sys_get_temp_dir().'/'.uniqid('setting_').'.png';
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=').uniqid());
            $form['setting[value]']->upload($file);
            $this->client->submit($form);

            $value = $this->findSetting($setting->getName())?->getRawValue();
            if (!$granted) {
                self::assertResponseStatusCodeSame(403, $label);
                self::assertSame('424242', $value, $label);
                continue;
            }
            self::assertResponseRedirects($url, 302, $label);
            self::assertNotSame('424242', $value, $label);

            // An SVG that cannot be sanitized is a form error, and the document is kept.
            file_put_contents($file, '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>');
            $form = $this->client->request('GET', $url)->filter('#edit-setting-form')->form();
            $form['setting[value]']->upload($file);
            $this->client->submit($form);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('File type &quot;.svg&quot; is not allowed', (string) $this->client->getResponse()->getContent());
            self::assertSame($value, $this->findSetting($setting->getName())?->getRawValue());
            $document = $this->em()->find(Document::class, (int) $value);
            self::assertNotNull($document, $label);
            $this->created[] = [Document::class, (int) $document->getId()];
        }
    }

    /**
     * A secret value is never rendered back: its field is empty, and submitting it empty keeps the value.
     */
    public function testSecretValueIsMaskedAndKeptWhenEmpty(): void
    {
        $setting = $this->createSetting();
        $setting->setSecret(true)->setValue('s3cr3t');
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');
        $value = 's3cr3t';

        foreach ([
            'edit page' => ['/rz-admin/settings/edit/'.$setting->getId(), '#edit-setting-form', 'setting[value]'],
            'inline edit' => ['/rz-admin/settings?search='.$setting->getName(), 'form[name="'.$setting->getName().'"]', $setting->getName().'[value]'],
        ] as $label => [$url, $selector, $field]) {
            $crawler = $this->client->request('GET', $url);
            self::assertStringNotContainsString($value, (string) $this->client->getResponse()->getContent(), $label);
            $this->client->submit($crawler->filter($selector)->form());
            self::assertResponseRedirects(null, 302, $label);
            self::assertSame($value, $this->findSetting($setting->getName())?->getRawValue(), $label.': empty keeps the value');

            $value = 'new-'.uniqid();
            $crawler = $this->client->request('GET', $url);
            $this->client->submit($crawler->filter($selector)->form([$field => $value]));
            self::assertResponseRedirects(null, 302, $label);
            $stored = $this->findSetting($setting->getName());
            self::assertSame($value, $stored?->getRawValue(), $label);
            self::assertTrue($stored?->isSecret(), $label);
        }
    }

    /**
     * The settings list and the settings explorer never search a secret value, and ignore a sort on values: either
     * would let a secret value be rebuilt character by character.
     */
    public function testSecretValueIsNeitherSearchedNorSorted(): void
    {
        [$first, $second] = [$this->createSetting(), $this->createSetting()];
        if (strcmp($first->getName(), $second->getName()) > 0) {
            [$first, $second] = [$second, $first];
        }
        // Value order is the reverse of the name order.
        $first->setSecret(true)->setValue('zz-'.$this->token.'-hidden');
        $second->setValue('aa-'.$this->token.'-shown');
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');

        $list = function (array $query): string {
            $this->client->request('GET', '/rz-admin/settings', $query);
            self::assertResponseIsSuccessful();

            return (string) $this->client->getResponse()->getContent();
        };
        $explore = function (array $query): array {
            $this->client->request('GET', '/rz-admin/ajax/provider/explore', ['providerClass' => SettingsProvider::class, ...$query]);
            self::assertResponseIsSuccessful();
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

            return array_column($response['entities'], 'displayable');
        };

        self::assertStringNotContainsString($first->getName(), $list(['search' => $this->token.'-hidden']));
        self::assertStringContainsString($second->getName(), $list(['search' => $this->token.'-shown']));
        self::assertNotContains($first->getName(), $explore(['search' => $this->token.'-hidden']));
        self::assertContains($second->getName(), $explore(['search' => $this->token.'-shown']));

        $sorted = ['search' => $this->namePrefix(), 'field' => 'value', 'ordering' => 'asc'];
        $content = $list($sorted);
        self::assertNotFalse($position = strpos($content, $first->getName()));
        self::assertGreaterThan($position, strpos($content, $second->getName()), 'Listed by name, not by value.');
        self::assertSame([$first->getName(), $second->getName()], $explore($sorted));
    }

    public function testInvalidInlineValueIsRefused(): void
    {
        $setting = $this->createSetting();
        $setting->setType(FieldType::EMAIL_T)->setValue('kept@test.test');
        $this->em()->flush();
        $url = '/rz-admin/settings?search='.$setting->getName();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');

        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('form[name="'.$setting->getName().'"]')->form([$setting->getName().'[value]' => 'not an email']);
        $this->client->xmlHttpRequest('POST', $url, $form->getPhpValues());

        self::assertResponseStatusCodeSame(422);
        self::assertSame('kept@test.test', $this->findSetting($setting->getName())?->getRawValue());
    }

    public function testNormalizedDuplicateNameIsRefused(): void
    {
        $setting = $this->createSetting();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/settings/add');
        $this->client->submit($crawler->filter('#add-setting-form')->form([
            'setting[name]' => strtoupper(str_replace('_', ' ', $setting->getName())),
        ]));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('#add-setting-form .uk-alert-danger');
        self::assertCount(1, $this->em()->getRepository(Setting::class)->findBy(['name' => $setting->getName()]));
    }

    public function testImportIsGrantedFromSettingsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/settings/import');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_import_'.$this->letters();
            $file = tempnam(sys_get_temp_dir(), 'settings').'.json';
            file_put_contents($file, json_encode([['name' => $name, 'value' => 'imported', 'type' => 0]], \JSON_THROW_ON_ERROR));
            $form = $crawler->filter('input[name="form[setting_file]"]')->closest('form')?->form() ?? self::fail($label);
            $form['form[setting_file]']->upload($file);
            $this->client->submit($form);
            unlink($file);

            self::assertResponseRedirects('/rz-admin/settings', 302, $label);
            self::assertNotNull($this->findSetting($name), $label);
        }
    }

    /**
     * One invalid setting among valid ones: the file is refused with the path of the invalid value, nothing is saved.
     */
    public function testInvalidImportIsRefusedWithoutPartialEffect(): void
    {
        $setting = $this->createSetting();
        $setting->setValue('kept');
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');
        $name = $this->namePrefix().'_import_'.$this->letters();
        $file = tempnam(sys_get_temp_dir(), 'settings').'.json';
        file_put_contents($file, json_encode([
            ['name' => $name, 'value' => 'imported'],
            ['name' => $setting->getName(), 'value' => 'changed'],
            ['name' => $name.'_email', 'type' => FieldType::EMAIL_T->value, 'value' => 'not an email'],
        ], \JSON_THROW_ON_ERROR));

        $crawler = $this->client->request('GET', '/rz-admin/settings/import');
        $form = $crawler->filter('input[name="form[setting_file]"]')->closest('form')?->form() ?? self::fail();
        $form['form[setting_file]']->upload($file);
        $this->client->submit($form);
        unlink($file);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('form', '[2][value]');
        self::assertNull($this->findSetting($name));
        self::assertSame('kept', $this->findSetting($setting->getName())?->getRawValue());
    }

    public function testExportIsReadBackByImport(): void
    {
        $group = $this->createGroup();
        $this->createSetting($group);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_SETTINGS']), 'main');

        $this->client->request('GET', '/rz-admin/settings/export/'.$group->getId());
        self::assertResponseIsSuccessful();
        $export = (string) $this->client->getResponse()->getContent();
        self::assertCount(1, json_decode($export, true));

        $file = tempnam(sys_get_temp_dir(), 'settings').'.json';
        file_put_contents($file, $export);
        $crawler = $this->client->request('GET', '/rz-admin/settings/import');
        $form = $crawler->filter('input[name="form[setting_file]"]')->closest('form')?->form() ?? self::fail();
        $form['form[setting_file]']->upload($file);
        $this->client->submit($form);
        unlink($file);

        self::assertResponseRedirects('/rz-admin/settings');
        $this->client->request('GET', '/rz-admin/settings/export/'.$group->getId());
        self::assertSame($export, $this->client->getResponse()->getContent());
    }

    public function testGroupAddIsGrantedFromSettingsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/setting-groups/add');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_group_add_'.$this->letters();
            $this->client->submit($crawler->filter('#add-settingGroup-form')->form(['setting_group[name]' => $name]));

            $group = $this->findGroup($name);
            self::assertNotNull($group, $label);
            self::assertResponseRedirects('/rz-admin/setting-groups/edit/'.$group->getId(), 302, $label);
        }
    }

    public function testGroupEditIsGrantedFromSettingsRoleOnly(): void
    {
        $group = $this->createGroup();
        $url = '/rz-admin/setting-groups/edit/'.$group->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'_group_edited_'.$this->letters();
            $this->client->submit($crawler->filter('#edit-settingGroup-form')->form(['setting_group[name]' => $name]));

            self::assertResponseRedirects($url, 302, $label);
            self::assertSame($group->getId(), $this->findGroup($name)?->getId(), $label);
        }
    }

    public function testGroupDeleteIsGrantedFromSettingsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $group = $this->createGroup();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/setting-groups/delete/'.$group->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('input[name="form[_token]"]')->closest('form')?->form() ?? self::fail($label));

            self::assertResponseRedirects('/rz-admin/setting-groups', 302, $label);
            self::assertNull($this->findGroup($group->getName()), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles): bool
    {
        return [] !== array_intersect(['ROLE_SUPERADMIN', 'ROLE_ACCESS_SETTINGS'], $roles);
    }

    private function namePrefix(): string
    {
        return 'setting_access_'.$this->token;
    }

    /**
     * Setting names only keep lowercase letters.
     */
    private function letters(): string
    {
        return strtr(substr(md5(uniqid('', true)), 0, 10), '0123456789', 'ghijklmnop');
    }

    private function findSetting(string $name): ?Setting
    {
        $this->em()->clear();

        return $this->em()->getRepository(Setting::class)->findOneBy(['name' => $name]);
    }

    private function findGroup(string $name): ?SettingGroup
    {
        $this->em()->clear();

        return $this->em()->getRepository(SettingGroup::class)->findOneBy(['name' => $name]);
    }

    private function createSetting(?SettingGroup $group = null, bool $visible = true): Setting
    {
        $setting = new Setting();
        $setting->setName($this->namePrefix().'_'.$this->letters());
        $setting->setVisible($visible);
        $setting->setSettingGroup(null !== $group ? $this->em()->find(SettingGroup::class, $group->getId()) : null);
        $this->em()->persist($setting);
        $this->em()->flush();
        $this->created[] = [Setting::class, (int) $setting->getId()];

        return $setting;
    }

    private function createGroup(): SettingGroup
    {
        $group = new SettingGroup();
        $group->setName($this->namePrefix().'_group_'.$this->letters());
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [SettingGroup::class, (int) $group->getId()];

        return $group;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('setting-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }
}
