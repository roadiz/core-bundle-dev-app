<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office pages editing custom forms and fields in a non-default translation, and the answer language they show.
 */
final class CustomFormTranslationPagesTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'cf-translation-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCustomFormTranslationIsSavedThroughTheManager(): void
    {
        $translation = $this->createTranslation();
        $field = $this->createField($this->createCustomForm(), FieldType::STRING_T, null, 'Contact');
        $customForm = $field->getCustomForm();
        $url = '/rz-admin/custom-forms/edit/'.$customForm->getId().'/translation/'.$translation->getId();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/edit/'.$customForm->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.translation-bar a[href="'.$url.'"]'));

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#edit-customform-form')->form([
            'customform_translation[displayName]' => ' Translated name ',
            'customform_translation[email]' => 'translated@test.test',
            'customform_translation[groupLabels][0]' => 'Translated contact',
        ]));

        self::assertResponseRedirects($url);
        $this->em()->clear();
        $stored = $this->em()->getRepository(CustomFormTranslation::class)->findOneBy(['customForm' => $customForm->getId()]);
        self::assertInstanceOf(CustomFormTranslation::class, $stored);
        self::assertSame('Translated name', $stored->getDisplayName());
        self::assertSame('translated@test.test', $stored->getEmail());
        self::assertSame(['Contact' => 'Translated contact'], $stored->getGroupLabels());

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('#edit-customform-form')->form(['customform_translation[email]' => 'not-an-email']));
        self::assertResponseStatusCodeSame(200);
        $this->em()->clear();
        self::assertSame('translated@test.test', $this->em()->find(CustomFormTranslation::class, $stored->getId())?->getEmail());
    }

    public function testFieldTranslationAsksExistingChoicesAndRefusesDuplicateLabels(): void
    {
        $translation = $this->createTranslation();
        $field = $this->createField($this->createCustomForm(), FieldType::ENUM_T, 'red, blue');
        $url = '/rz-admin/custom-forms/fields/edit/'.$field->getId().'/translation/'.$translation->getId();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('input[name^="customformfield_translation[choiceLabels]"]'));

        $this->client->submit($crawler->filter('#edit-custom-form-field-form')->form([
            'customformfield_translation[choiceLabels][0]' => 'Same',
            'customformfield_translation[choiceLabels][1]' => 'Same',
        ]));
        self::assertResponseStatusCodeSame(200);
        $this->em()->clear();
        self::assertNull($this->reloadField($field)->getTranslationFor($translation));

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('#edit-custom-form-field-form')->form([
            'customformfield_translation[label]' => 'Couleur',
            'customformfield_translation[choiceLabels][0]' => 'Rouge',
        ]));
        self::assertResponseRedirects($url);
        $stored = $this->reloadField($field)->getTranslationFor($translation);
        self::assertSame('Couleur', $stored?->getLabel());
        self::assertSame(['red' => 'Rouge'], $stored->getChoiceLabels());
    }

    public function testDefaultTranslationRedirectsAndOtherRolesAreDenied(): void
    {
        $translation = $this->createTranslation();
        $field = $this->createField($this->createCustomForm(), FieldType::STRING_T);
        $customFormId = $field->getCustomForm()->getId();
        $default = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($default);

        $this->client->loginUser($this->createUser(['ROLE_ACCESS_CUSTOMFORMS']), 'main');
        $this->client->request('GET', '/rz-admin/custom-forms/edit/'.$customFormId.'/translation/'.$default->getId());
        self::assertResponseRedirects('/rz-admin/custom-forms/edit/'.$customFormId);
        $this->client->request('GET', '/rz-admin/custom-forms/fields/edit/'.$field->getId().'/translation/'.$default->getId());
        self::assertResponseRedirects('/rz-admin/custom-forms/fields/edit/'.$field->getId());

        $this->client->loginUser($this->createUser([]), 'main');
        foreach ([
            '/rz-admin/custom-forms/edit/'.$customFormId.'/translation/'.$translation->getId() => ['customform_translation' => ['displayName' => 'denied']],
            '/rz-admin/custom-forms/fields/edit/'.$field->getId().'/translation/'.$translation->getId() => ['customformfield_translation' => ['label' => 'denied']],
        ] as $url => $values) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', $url, $values);
            self::assertResponseStatusCodeSame(403);
        }
        $this->em()->clear();
        self::assertFalse($this->em()->find(CustomForm::class, $customFormId)?->isTranslated());
    }

    public function testAnswerLanguageIsShownOnceTheCustomFormIsTranslated(): void
    {
        $customForm = $this->createCustomForm();
        $answer = (new CustomFormAnswer())->setCustomForm($customForm)->setIp('127.0.0.1')->setLocale('zz');
        $this->em()->persist($answer);
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $this->client->request('GET', '/rz-admin/custom-form-answers/'.$customForm->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<td>zz</td>', (string) $this->client->getResponse()->getContent());

        $customForm = $this->em()->find(CustomForm::class, $customForm->getId());
        self::assertInstanceOf(CustomForm::class, $customForm);
        $this->em()->persist((new CustomFormTranslation($customForm, $this->createTranslation()))->setDisplayName('Translated'));
        $this->em()->flush();

        $this->client->request('GET', '/rz-admin/custom-form-answers/'.$customForm->getId());
        self::assertStringContainsString('<td>zz</td>', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/rz-admin/custom-form-answers/fields/'.$answer->getId());
        self::assertStringContainsString('<td>zz</td>', (string) $this->client->getResponse()->getContent());
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName($this->prefix.'-'.uniqid())->setLocale((string) $locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        // Removed last: custom forms and their translations are created after it.
        array_unshift($this->created, [Translation::class, (int) $translation->getId()]);

        return $translation;
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = (new CustomForm())->setDisplayName($this->prefix.'-'.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function createField(CustomForm $customForm, FieldType $type, ?string $defaultValues = null, ?string $groupName = null): CustomFormField
    {
        $field = (new CustomFormField())
            ->setLabel('Field '.uniqid())
            ->setType($type)
            ->setDefaultValues($defaultValues)
            ->setGroupName($groupName)
            ->setCustomForm($customForm);
        $this->em()->persist($field);
        $this->em()->flush();

        return $field;
    }

    private function reloadField(CustomFormField $field): CustomFormField
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(CustomFormField::class, $field->getId());
        self::assertInstanceOf(CustomFormField::class, $reloaded);

        return $reloaded;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $this->em()->clear();
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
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
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
