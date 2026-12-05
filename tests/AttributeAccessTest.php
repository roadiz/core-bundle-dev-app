<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Back-office attribute and attribute group pages grant and deny access from the attributes
 * roles: each page keeps the exact roles it required before going through AttributeVoter.
 */
final class AttributeAccessTest extends WebTestCase
{
    private const string ATTRIBUTES = 'ROLE_ACCESS_ATTRIBUTES';
    private const string DELETE = 'ROLE_ACCESS_ATTRIBUTES_DELETE';

    private const array ROLE_SETS = [
        'backend user only' => [],
        'attributes' => [self::ATTRIBUTES],
        'attributes delete' => [self::DELETE],
        'attributes + delete' => [self::ATTRIBUTES, self::DELETE],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<int> */
    private array $userIds = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Attributes and groups created by requests are looked up by their code or canonical name.
        foreach ($em->getRepository(Attribute::class)->findAll() as $attribute) {
            if (str_starts_with($attribute->getCode(), $this->namePrefix())) {
                $em->remove($attribute);
            }
        }
        $em->flush();
        foreach ($em->getRepository(AttributeGroup::class)->findAll() as $group) {
            if (str_starts_with((string) $group->getCanonicalName(), $this->namePrefix())) {
                $em->remove($group);
            }
        }
        foreach ($this->userIds as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
            }
        }
        $em->flush();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'attribute list' => ['/rz-admin/attributes', self::ATTRIBUTES];
        yield 'attribute add' => ['/rz-admin/attributes/add', self::ATTRIBUTES];
        yield 'attribute edit' => ['/rz-admin/attributes/edit/{attribute}', self::ATTRIBUTES];
        yield 'attribute delete' => ['/rz-admin/attributes/delete/{attribute}', self::DELETE];
        yield 'attribute bulk delete' => ['/rz-admin/attributes/bulk-delete', self::DELETE];
        yield 'attribute export' => ['/rz-admin/attributes/export-all', self::ATTRIBUTES];
        yield 'attribute import' => ['/rz-admin/attributes/import', self::ATTRIBUTES];
        yield 'group list' => ['/rz-admin/attributes/groups', self::ATTRIBUTES];
        yield 'group add' => ['/rz-admin/attributes/groups/add', self::ATTRIBUTES];
        yield 'group edit' => ['/rz-admin/attributes/groups/edit/{group}', self::ATTRIBUTES];
        // Rozier requires the attributes role, not the attributes deletion one, to delete a group.
        yield 'group delete' => ['/rz-admin/attributes/groups/delete/{group}', self::ATTRIBUTES];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromRequiredRoleOnly(string $page, string $role): void
    {
        $url = strtr($page, [
            '{attribute}' => (string) $this->createAttribute()->getId(),
            '{group}' => (string) $this->createGroup()->getId(),
        ]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles, $role) ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testDeleteButtonsAreShownFromDeletionRoleOnly(): void
    {
        $attribute = $this->createAttribute();
        $group = $this->createGroup();
        $attributeDelete = '/rz-admin/attributes/delete/'.$attribute->getId();
        $groupDelete = '/rz-admin/attributes/groups/delete/'.$group->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                continue;
            }
            $expected = $this->isGranted($roles, self::DELETE) ? 1 : 0;
            $this->client->loginUser($this->createUser($roles), 'main');

            $crawler = $this->client->request('GET', '/rz-admin/attributes');
            self::assertResponseIsSuccessful($label);
            self::assertCount($expected, $crawler->filter('.table-actions-row a[href="'.$attributeDelete.'"]'), $label);

            $crawler = $this->client->request('GET', '/rz-admin/attributes/edit/'.$attribute->getId());
            self::assertResponseIsSuccessful($label);
            self::assertCount($expected, $crawler->filter('.actions-menu a[href="'.$attributeDelete.'"]'), $label);

            $crawler = $this->client->request('GET', '/rz-admin/attributes/groups');
            self::assertResponseIsSuccessful($label);
            self::assertCount($expected, $crawler->filter('.table-actions-row a[href="'.$groupDelete.'"]'), $label);

            $crawler = $this->client->request('GET', '/rz-admin/attributes/groups/edit/'.$group->getId());
            self::assertResponseIsSuccessful($label);
            self::assertCount($expected, $crawler->filter('.actions-menu a[href="'.$groupDelete.'"]'), $label);
        }
    }

    public function testAddAttributeIsGrantedFromAttributesRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/attributes/add');
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/attributes/add', ['attribute' => ['code' => $this->namePrefix().'-denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $code = $this->namePrefix().'-add-'.++$i;
            $this->client->submit($crawler->filter('#add-attribute-form')->form(['attribute[code]' => $code]));

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findAttribute($code), $label);
        }
        self::assertNull($this->findAttribute($this->namePrefix().'-denied'));
    }

    public function testEditAttributeIsGrantedFromAttributesRoleOnly(): void
    {
        $attribute = $this->createAttribute();
        $url = '/rz-admin/attributes/edit/'.$attribute->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['attribute' => ['weight' => '7']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('#edit-attribute-form')->form(['attribute[weight]' => (string) \strlen($label)]));

            self::assertResponseRedirects(null, 302, $label);
            self::assertSame(\strlen($label), $this->findAttribute($attribute->getCode())?->getWeight(), $label);
        }
    }

    public function testDeleteAttributeIsGrantedFromDeletionRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $attribute = $this->createAttribute();
            $url = '/rz-admin/attributes/delete/'.$attribute->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::DELETE)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findAttribute($attribute->getCode()), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/attributes', 302, $label);
            self::assertNull($this->findAttribute($attribute->getCode()), $label);
        }
    }

    public function testBulkDeleteAttributeIsGrantedFromDeletionRoleOnly(): void
    {
        // The listing renders the bulk form, with the CSRF token shared by its confirmation form;
        // the session, and its token, is kept when logging in another user.
        $this->client->loginUser($this->createUser(['ROLE_SUPERADMIN']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/attributes');
        $token = (string) $crawler->filter('input[name="bulk-delete[_token]"]')->attr('value');

        foreach (self::ROLE_SETS as $label => $roles) {
            $attribute = $this->createAttribute();
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('POST', '/rz-admin/attributes/bulk-delete', [
                'bulk-delete' => ['id' => json_encode([$attribute->getId()]), '_token' => $token],
            ]);

            if (!$this->isGranted($roles, self::DELETE)) {
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findAttribute($attribute->getCode()), $label);
                continue;
            }
            self::assertResponseRedirects('/rz-admin/attributes', 302, $label);
            self::assertNull($this->findAttribute($attribute->getCode()), $label);
        }
    }

    public function testImportIsGrantedFromAttributesRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $code = $this->namePrefix().'-import-'.++$i;
            $file = sys_get_temp_dir().'/'.$code.'.json';
            file_put_contents($file, json_encode([['code' => $code, 'type' => Attribute::STRING_T]]));
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/attributes/import');
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/attributes/import', [], [
                    'attribute_import' => ['file' => new UploadedFile($file, 'attributes.json', 'application/json', null, true)],
                ]);
                unlink($file);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNull($this->findAttribute($code), $label);
                continue;
            }
            $form = $crawler->filter('#import-item-form')->form();
            $form['attribute_import[file]']->upload($file);
            $this->client->submit($form);
            unlink($file);

            self::assertResponseRedirects('/rz-admin/attributes', 302, $label);
            self::assertNotNull($this->findAttribute($code), $label);
        }
    }

    public function testAddGroupIsGrantedFromAttributesRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/attributes/groups/add');
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/attributes/groups/add', ['attribute_group' => ['canonicalName' => $this->namePrefix().'-denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'-add-'.++$i;
            $this->client->submit($crawler->filter('#add-attribute-group-form')->form(['attribute_group[canonicalName]' => $name]));

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findGroup($name), $label);
        }
        self::assertNull($this->findGroup($this->namePrefix().'-denied'));
    }

    public function testEditGroupIsGrantedFromAttributesRoleOnly(): void
    {
        $group = $this->createGroup();
        $url = '/rz-admin/attributes/groups/edit/'.$group->getId();

        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['attribute_group' => ['canonicalName' => $this->namePrefix().'-denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'-edit-'.++$i;
            $this->client->submit($crawler->filter('#edit-attribute-form')->form(['attribute_group[canonicalName]' => $name]));

            self::assertResponseRedirects(null, 302, $label);
            self::assertSame($group->getId(), $this->findGroup($name)?->getId(), $label);
        }
        self::assertNull($this->findGroup($this->namePrefix().'-denied'));
    }

    public function testDeleteGroupIsGrantedFromAttributesRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $group = $this->createGroup();
            $url = '/rz-admin/attributes/groups/delete/'.$group->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::ATTRIBUTES)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findGroup((string) $group->getCanonicalName()), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/attributes/groups', 302, $label);
            self::assertNull($this->findGroup((string) $group->getCanonicalName()), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles, string $role): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array($role, $roles, true);
    }

    private function namePrefix(): string
    {
        return 'attr-access-'.$this->token;
    }

    private function findAttribute(string $code): ?Attribute
    {
        $this->em()->clear();

        return $this->em()->getRepository(Attribute::class)->findOneBy(['code' => $code]);
    }

    private function findGroup(string $canonicalName): ?AttributeGroup
    {
        $this->em()->clear();

        return $this->em()->getRepository(AttributeGroup::class)->findOneBy(['canonicalName' => $canonicalName]);
    }

    private function createAttribute(): Attribute
    {
        $attribute = new Attribute();
        $attribute->setCode($this->namePrefix().'-'.uniqid());
        // Listed first: attributes are ordered by descending weight.
        $attribute->setWeight(100000);
        $this->em()->persist($attribute);
        $this->em()->flush();

        return $attribute;
    }

    private function createGroup(): AttributeGroup
    {
        $group = new AttributeGroup();
        $group->setCanonicalName($this->namePrefix().'-'.uniqid());
        $this->em()->persist($group);
        $this->em()->flush();

        return $group;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $this->em()->clear();
        $user = new User();
        $user->setUsername('attr-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
