<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office custom form and custom form field pages grant and deny access from the custom
 * forms roles: each page keeps the exact roles it required before going through CustomFormVoter.
 */
final class CustomFormAccessTest extends WebTestCase
{
    private const string CUSTOMFORMS = 'ROLE_ACCESS_CUSTOMFORMS';
    private const string DELETE = 'ROLE_ACCESS_CUSTOMFORMS_DELETE';
    private const string RETENTION = 'ROLE_ACCESS_CUSTOMFORMS_RETENTION';
    private const string WEBHOOKS = 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS';

    private const array ROLE_SETS = [
        'backend user only' => [],
        'custom forms' => [self::CUSTOMFORMS],
        'custom forms delete' => [self::DELETE],
        'custom forms retention' => [self::RETENTION],
        'custom forms webhooks' => [self::WEBHOOKS],
        'custom forms + delete' => [self::CUSTOMFORMS, self::DELETE],
        'custom forms + retention' => [self::CUSTOMFORMS, self::RETENTION],
        'custom forms + webhooks' => [self::CUSTOMFORMS, self::WEBHOOKS],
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
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Custom forms created or duplicated by requests are looked up by name; fields are deleted in cascade.
        $created = [];
        foreach ($em->getRepository(CustomForm::class)->findAll() as $customForm) {
            if (str_starts_with($customForm->getName(), $this->namePrefix())) {
                $created[] = [CustomForm::class, (int) $customForm->getId()];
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
     * @return iterable<string, array{string, string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'custom form list' => ['/rz-admin/custom-forms', self::CUSTOMFORMS];
        yield 'custom form add' => ['/rz-admin/custom-forms/add', self::CUSTOMFORMS];
        yield 'custom form edit' => ['/rz-admin/custom-forms/edit/{form}', self::CUSTOMFORMS];
        yield 'custom form delete' => ['/rz-admin/custom-forms/delete/{form}', self::CUSTOMFORMS];
        yield 'custom form usage' => ['/rz-admin/custom-forms/usage/{form}', self::CUSTOMFORMS];
        yield 'custom form webhook' => ['/rz-admin/custom-forms/webhook/{form}', self::WEBHOOKS];
        yield 'custom form explorer' => ['/rz-admin/ajax/custom-forms/explore', self::CUSTOMFORMS];
        yield 'custom forms by id' => ['/rz-admin/ajax/custom-forms/list?ids[]={form}', self::CUSTOMFORMS];
        yield 'field list' => ['/rz-admin/custom-forms/fields/{form}', self::CUSTOMFORMS];
        yield 'field add' => ['/rz-admin/custom-forms/fields/add/{form}', self::CUSTOMFORMS];
        yield 'field edit' => ['/rz-admin/custom-forms/fields/edit/{field}', self::CUSTOMFORMS];
        yield 'field delete' => ['/rz-admin/custom-forms/fields/delete/{field}', self::DELETE];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromRequiredRoleOnly(string $page, string $role): void
    {
        $field = $this->createField($this->createCustomForm());
        $url = strtr($page, [
            '{form}' => (string) $field->getCustomForm()->getId(),
            '{field}' => (string) $field->getId(),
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

    public function testEditPagesShowActionsFromTheirRoleOnly(): void
    {
        $field = $this->createField($this->createCustomForm());
        $customFormId = $field->getCustomForm()->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                continue;
            }
            $this->client->loginUser($this->createUser($roles), 'main');

            $crawler = $this->client->request('GET', '/rz-admin/custom-forms/edit/'.$customFormId);
            self::assertResponseIsSuccessful($label);
            self::assertCount(
                $this->isGranted($roles, self::WEBHOOKS) ? 1 : 0,
                $crawler->filter('a[href="/rz-admin/custom-forms/webhook/'.$customFormId.'"]'),
                $label
            );
            self::assertCount(
                $this->isGranted($roles, self::DELETE) ? 1 : 0,
                $crawler->filter('.actions-menu a[href="/rz-admin/custom-forms/delete/'.$customFormId.'"]'),
                $label
            );
            self::assertCount(
                $this->isGranted($roles, self::RETENTION) ? 1 : 0,
                $crawler->filter('select[name="customform[retentionTime]"]'),
                $label
            );

            $crawler = $this->client->request('GET', '/rz-admin/custom-forms/fields/edit/'.$field->getId());
            self::assertResponseIsSuccessful($label);
            self::assertCount(
                $this->isGranted($roles, self::DELETE) ? 1 : 0,
                $crawler->filter('.actions-menu a[href="/rz-admin/custom-forms/fields/delete/'.$field->getId().'"]'),
                $label
            );
        }
    }

    public function testAddCustomFormIsGrantedFromCustomFormsRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/custom-forms/add');
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/custom-forms/add', ['customform' => ['displayName' => $this->namePrefix().'-denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'-add-'.++$i;
            $this->client->submit($crawler->filter('#edit-customform-form')->form([
                'customform[displayName]' => $name,
                'customform[email]' => 'custom-form@test.test',
            ]));

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findCustomForm($name), $label);
        }
        self::assertNull($this->findCustomForm($this->namePrefix().'-denied'));
    }

    public function testEditCustomFormIsGrantedFromCustomFormsRoleOnly(): void
    {
        $customForm = $this->createCustomForm();
        $url = '/rz-admin/custom-forms/edit/'.$customForm->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['customform' => ['displayName' => 'denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $values = ['customform[displayName]' => $customForm->getDisplayName().' '.$label];
            if ($this->isGranted($roles, self::RETENTION)) {
                $values['customform[retentionTime]'] = 'P1M';
            }
            $this->client->submit($crawler->filter('#edit-customform-form')->form($values));

            self::assertResponseRedirects(null, 302, $label);
            $edited = $this->reloadCustomForm($customForm);
            self::assertSame($customForm->getDisplayName().' '.$label, $edited->getDisplayName(), $label);
            if ($this->isGranted($roles, self::RETENTION)) {
                self::assertSame('P1M', $edited->getRetentionTime(), $label);
            }
        }
    }

    public function testDeleteCustomFormIsGrantedFromCustomFormsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $customForm = $this->createCustomForm();
            $url = '/rz-admin/custom-forms/delete/'.$customForm->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findCustomForm($customForm->getName()), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/custom-forms', 302, $label);
            self::assertNull($this->findCustomForm($customForm->getName()), $label);
        }
    }

    public function testBulkDeleteCustomFormIsGrantedFromCustomFormsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $customForm = $this->createCustomForm();
            $this->client->loginUser($this->createUser($roles), 'main');
            // The listing renders the bulk form, with the CSRF token shared by its confirmation form.
            $crawler = $this->client->request('GET', '/rz-admin/custom-forms');
            $tokenField = $crawler->filter('input[name="bulk-delete[_token]"]');
            $token = $tokenField->count() > 0 ? $tokenField->attr('value') : '';
            $this->client->request('POST', '/rz-admin/custom-forms/bulk-delete', [
                'bulk-delete' => ['id' => json_encode([$customForm->getId()]), '_token' => $token],
            ]);

            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findCustomForm($customForm->getName()), $label);
                continue;
            }
            self::assertResponseRedirects(null, 302, $label);
            self::assertNull($this->findCustomForm($customForm->getName()), $label);
        }
    }

    public function testDuplicateCustomFormIsGrantedFromCustomFormsRoleOnly(): void
    {
        $customForm = $this->createCustomForm();
        $url = '/rz-admin/custom-forms/duplicate/'.$customForm->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                $this->client->request('POST', $url);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $crawler = $this->client->request('GET', '/rz-admin/custom-forms');
            self::assertResponseIsSuccessful($label);
            $this->client->submit($crawler->filter('form[action="'.$url.'"]')->form());

            self::assertResponseRedirects(null, 302, $label);
            self::assertDoesNotMatchRegularExpression(
                '#/custom-forms/edit/'.$customForm->getId().'$#',
                (string) $this->client->getResponse()->headers->get('Location'),
                $label
            );
        }
    }

    public function testWebhookIsGrantedFromWebhooksRoleOnly(): void
    {
        $customForm = $this->createCustomForm();
        $url = '/rz-admin/custom-forms/webhook/'.$customForm->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::WEBHOOKS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['customform_webhook' => ['webhookEnabled' => '1']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('#edit-customform-form')->form());

            self::assertResponseRedirects($url, 302, $label);
        }
        self::assertFalse($this->reloadCustomForm($customForm)->isWebhookEnabled());
    }

    public function testAddFieldIsGrantedFromCustomFormsRoleOnly(): void
    {
        $customForm = $this->createCustomForm();
        $url = '/rz-admin/custom-forms/fields/add/'.$customForm->getId();

        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['customformfield' => ['label' => 'denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('#add-node-type-field-form')->form([
                'customformfield[label]' => 'Added '.++$i,
                'customformfield[type]' => (string) FieldType::STRING_T->value,
            ]));

            self::assertResponseRedirects('/rz-admin/custom-forms/fields/'.$customForm->getId(), 302, $label);
        }
        $fields = $this->reloadCustomForm($customForm)->getFields();
        self::assertCount($i, $fields);
        // New fields are put last.
        self::assertSame(array_map(floatval(...), range(1, $i)), array_values($fields->map(fn (CustomFormField $field) => $field->getPosition())->toArray()));
    }

    public function testEditFieldIsGrantedFromCustomFormsRoleOnly(): void
    {
        $field = $this->createField($this->createCustomForm());
        $url = '/rz-admin/custom-forms/fields/edit/'.$field->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['customformfield' => ['label' => 'denied']]);
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('#edit-custom-form-field-form')->form(['customformfield[label]' => 'Edited '.$label]));

            self::assertResponseRedirects('/rz-admin/custom-forms/fields/'.$field->getCustomForm()->getId(), 302, $label);
            $this->em()->clear();
            self::assertSame('Edited '.$label, $this->em()->find(CustomFormField::class, $field->getId())?->getLabel(), $label);
        }
    }

    public function testFieldNameIsShownReadOnlyOnEditionOnly(): void
    {
        $field = $this->createField($this->createCustomForm());
        $name = $field->getName();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/fields/add/'.$field->getCustomForm()->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="customformfield[name]"]'), 'derived from the label on creation');

        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/fields/edit/'.$field->getId());
        $input = $crawler->filter('input[name="customformfield[name]"][disabled]');
        self::assertCount(1, $input);
        self::assertSame($name, $input->attr('value'));

        $form = $crawler->filter('#edit-custom-form-field-form')->form(['customformfield[label]' => 'Renamed label']);
        $values = $form->getPhpValues();
        $values['customformfield']['name'] = 'forged_name';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();
        $this->em()->clear();
        $stored = $this->em()->find(CustomFormField::class, $field->getId());
        self::assertSame('Renamed label', $stored?->getLabel());
        self::assertSame($name, $stored->getName(), 'a submitted name is ignored');
    }

    public function testDeleteFieldIsGrantedFromDeleteRoleOnly(): void
    {
        $customForm = $this->createCustomForm();

        foreach (self::ROLE_SETS as $label => $roles) {
            $field = $this->createField($customForm);
            $url = '/rz-admin/custom-forms/fields/delete/'.$field->getId();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles, self::DELETE)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => ['customFormFieldId' => (string) $field->getId()]]);
                self::assertResponseStatusCodeSame(403, $label);
                $this->em()->clear();
                self::assertNotNull($this->em()->find(CustomFormField::class, $field->getId()), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/custom-forms/fields/'.$customForm->getId(), 302, $label);
            $this->em()->clear();
            self::assertNull($this->em()->find(CustomFormField::class, $field->getId()), $label);
        }
    }

    /**
     * Ordering fields changes the custom form: it votes EDIT on it, as adding a field does.
     */
    public function testFieldPositionIsGrantedFromCustomFormsRoleOnly(): void
    {
        $customForm = $this->createCustomForm();
        $first = $this->createField($customForm);
        $second = $this->createField($customForm);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->jsonRequest('POST', '/rz-admin/ajax/custom-forms/fields/edit/position', [
                'csrfToken' => $this->ajaxToken(),
                'id' => $second->getId(),
                'nextId' => $first->getId(),
            ]);

            self::assertSame(
                $this->isGranted($roles, self::CUSTOMFORMS) ? 206 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles, string $role): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array($role, $roles, true);
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function namePrefix(): string
    {
        return 'cf-access-'.$this->token;
    }

    private function findCustomForm(string $name): ?CustomForm
    {
        $this->em()->clear();

        return $this->em()->getRepository(CustomForm::class)->findOneBy(['name' => $name]);
    }

    private function reloadCustomForm(CustomForm $customForm): CustomForm
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(CustomForm::class, $customForm->getId());
        self::assertInstanceOf(CustomForm::class, $reloaded);

        return $reloaded;
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setDisplayName($this->namePrefix().'-'.uniqid());
        $customForm->setEmail('custom-form@test.test');
        $this->em()->persist($customForm);
        $this->em()->flush();

        return $customForm;
    }

    private function createField(CustomForm $customForm): CustomFormField
    {
        $customForm = $this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm;
        $field = new CustomFormField();
        $field->setLabel('Field '.uniqid());
        $field->setType(FieldType::STRING_T);
        $field->setCustomForm($customForm);
        $field->setPosition(\count($customForm->getFields()));
        $this->em()->persist($field);
        $this->em()->flush();

        return $field;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        // Requests share the entity manager: drop entities a page left unsaved (a new field added to its form).
        $this->em()->clear();
        $user = new User();
        $user->setUsername('cf-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
