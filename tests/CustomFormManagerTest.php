<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldTranslationInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormRetentionTime;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormTranslationInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldTranslation;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\EntityHandler\CustomFormHandler;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\RozierBundle\Form\CustomFormWebhookType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Twig\Environment;

/**
 * CustomFormManager votes CustomFormVoter for an explicit actor, checks without any effect, keeps the technical name
 * once saved, requires deleting the answers to delete a custom form that has some, duplicates without answers,
 * validates webhooks without reporting their configuration values nor keeping those of a previous provider, keeps
 * private attachments when a deletion is rolled back, and manages fields: unique names fixed once saved,
 * warnings about answer values, and ordering within the custom form. Translations are voted like their custom form,
 * refused for the default translation, trimmed, deleted when empty, keep their choice labels distinct, and are
 * duplicated and deleted with their custom form or field. Changes shown by nodes-sources purge the cache once committed.
 */
final class CustomFormManagerTest extends WebTestCase
{
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_CUSTOMFORMS_DELETE'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'cfm-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        // Custom forms created by the manager or the back-office are found by their name.
        foreach ($em->getRepository(CustomForm::class)->findAll() as $customForm) {
            if (str_starts_with($customForm->getName(), $this->prefix)) {
                $this->created[] = [CustomForm::class, (int) $customForm->getId()];
            }
        }
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        try {
            $this->manager()->checkCreate($this->actor(['ROLE_BACKEND_USER']), $this->input());
            self::fail('Creating a custom form requires ROLE_ACCESS_CUSTOMFORMS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->create($this->actor(self::ROLES, readOnly: true), $this->input());
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        self::assertTrue($this->manager()->checkCreate($this->actor(self::ROLES, readOnly: true), $this->input())->isValid());
        try {
            $this->manager()->checkCreate($this->actor(self::ROLES), $this->input(retentionTime: CustomFormRetentionTime::OneMonth));
            self::fail('Setting a retention time requires ROLE_ACCESS_CUSTOMFORMS_RETENTION.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(0, $this->em()->getRepository(CustomForm::class)->count(['name' => $this->prefix]));
    }

    public function testNameIsFixedOnceSavedAndValuesAreValidated(): void
    {
        $actor = $this->actor(self::ROLES);
        $customForm = $this->manager()->create($actor, $this->input());
        self::assertSame($this->prefix.'-contact', $customForm->getName());

        // The display name of another custom form gives the same name: refused, not a database error.
        self::assertSame(['name'], $this->paths($this->manager()->checkCreate($actor, $this->input())->violations));
        self::assertSame(['color', 'email'], $this->paths($this->manager()->checkCreate(
            $this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_RETENTION']),
            $this->input($this->prefix.' other', email: 'valid@test.test, not-an-email', color: 'red'),
        )->violations));

        $check = $this->manager()->checkUpdate($actor, $customForm, $this->input($this->prefix.' Renamed'));
        self::assertTrue($check->isValid());
        self::assertArrayNotHasKey('custom_forms/'.$customForm->getId().'/name', $check->changes);
        self::assertSame($this->prefix.' Contact', $this->reload($customForm)->getDisplayName(), 'check has no effect');

        $customForm = $this->reload($customForm);
        $this->manager()->update($actor, $customForm, $this->input($this->prefix.' Renamed'));
        $customForm = $this->reload($customForm);
        self::assertSame($this->prefix.' Renamed', $customForm->getDisplayName());
        self::assertSame($this->prefix.'-contact', $customForm->getName());
    }

    /**
     * Values stored before their constraint existed (notification emails separated by semicolons, a named color)
     * never block other edits; they are validated once changed.
     */
    public function testStoredInvalidValuesAreCheckedWhenChangedOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $customForm = $this->manager()->create($actor, $this->input());
        $customForm->setEmail('a@test.test; b@test.test')->setColor('red');
        $this->em()->flush();
        $customForm = $this->reload($customForm);

        $input = CustomFormInput::fromCustomForm($customForm);
        $input->displayName = $this->prefix.' Renamed';
        self::assertTrue($this->manager()->checkUpdate($actor, $customForm, $input)->isValid());
        $input->email = 'c@test.test; d@test.test';
        $input->color = 'blue';
        self::assertSame(['color', 'email'], $this->paths($this->manager()->checkUpdate($actor, $customForm, $input)->violations));
    }

    /**
     * Field values stored before their constraint existed (a type no longer offered, a label shared by two fields)
     * never block other edits of the field; they are validated once changed.
     */
    public function testStoredInvalidFieldValuesAreCheckedWhenChangedOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $customForm = $this->manager()->create($actor, $this->input());
        $this->createField($customForm, 'email');
        $this->createField($customForm, 'phone');
        $field = $this->createField($customForm, 'other');
        $field->setLabel('email')->setType(FieldType::YAML_T);
        $this->em()->flush();
        $field = $this->reloadField($field);

        $input = CustomFormFieldInput::fromField($field);
        $input->required = true;
        self::assertTrue($this->manager()->checkUpdateField($actor, $field, $input)->isValid());
        $input->type = FieldType::JSON_T;
        self::assertSame(['type'], $this->paths($this->manager()->checkUpdateField($actor, $field, $input)->violations));
        $input->label = 'phone';
        self::assertSame(['label', 'type'], $this->paths($this->manager()->checkUpdateField($actor, $field, $input)->violations));
    }

    public function testRetentionTimeChangesAreVoted(): void
    {
        $customForm = $this->manager()->create($this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_RETENTION']), $this->input(retentionTime: CustomFormRetentionTime::OneMonth));
        $actor = $this->actor(self::ROLES);
        // The retention time is kept: no retention vote.
        self::assertTrue($this->manager()->checkUpdate($actor, $customForm, $this->input($this->prefix.' Kept', retentionTime: CustomFormRetentionTime::OneMonth))->isValid());
        try {
            $this->manager()->checkUpdate($actor, $customForm, $this->input(retentionTime: null));
            self::fail('Changing the retention time requires ROLE_ACCESS_CUSTOMFORMS_RETENTION.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testDeletingAnswersRequiresTheDeletionRole(): void
    {
        $empty = $this->manager()->create($this->actor(self::ROLES), $this->input($this->prefix.' empty'));
        $answered = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $this->createAnswer($answered);
        $this->createAnswer($answered);
        $actor = $this->actor(self::ROLES);

        self::assertSame([], $this->manager()->checkDelete($actor, $empty)->warnings);
        try {
            $this->manager()->checkDelete($actor, $answered);
            self::fail('Deleting the answers of a custom form requires ROLE_ACCESS_CUSTOMFORMS_DELETE.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $check = $this->manager()->checkDelete($this->actor(self::DELETE_ROLES), $answered);
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString('2', $check->warnings[0]);

        $ids = [$empty->getId(), $answered->getId()];
        $this->manager()->delete($actor, $empty);
        $this->manager()->delete($this->actor(self::DELETE_ROLES), $this->reload($answered));
        $this->em()->clear();
        foreach ($ids as $id) {
            self::assertNull($this->em()->find(CustomForm::class, $id));
        }
        self::assertSame(0, $this->em()->getRepository(CustomFormAnswer::class)->count(['customForm' => $ids[1]]));
    }

    public function testDuplicateCopiesFieldsAndWebhookButNoAnswer(): void
    {
        $translation = $this->createTranslation();
        $source = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $this->createField($source, 'email');
        $this->createAnswer($source);
        $source = $this->reload($source);
        $source->setWebhookEnabled(true)->setWebhookProvider('generic_http');
        $translation = $this->em()->find(Translation::class, $translation->getId());
        self::assertInstanceOf(Translation::class, $translation);
        (new CustomFormTranslation($source, $translation))->setDisplayName('Translated');
        $sourceField = $source->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $sourceField);
        (new CustomFormFieldTranslation($sourceField, $translation))->setLabel('Translated email');
        $this->em()->flush();

        $actor = $this->actor(self::ROLES);
        $count = $this->em()->getRepository(CustomForm::class)->count([]);
        $check = $this->manager()->checkDuplicate($actor, $source);
        self::assertTrue($check->isValid());
        self::assertCount(1, $check->warnings, 'the enabled webhook is copied');
        $this->em()->flush();
        self::assertSame($count, $this->em()->getRepository(CustomForm::class)->count([]), 'check has no effect');

        $copy = $this->manager()->duplicate($actor, $this->reload($source));
        $copy = $this->reload($copy);
        self::assertNotSame($source->getId(), $copy->getId());
        self::assertStringStartsWith($this->prefix.'-contact-', $copy->getName());
        self::assertSame(['email'], $copy->getFieldsNames());
        self::assertSame(0, $this->em()->getRepository(CustomFormAnswer::class)->count(['customForm' => $copy->getId()]));
        self::assertTrue($copy->isWebhookEnabled());
        self::assertSame('Translated', $copy->getDisplayNameFor($translation));
        $copyField = $copy->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $copyField);
        self::assertSame('Translated email', $copyField->getLabelFor($translation));
        self::assertCount(1, $this->reload($source)->getTranslations(), 'the source keeps its translation');
    }

    public function testTranslationsAreVotedAndRefusedForTheDefaultTranslation(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $field = $this->createField($customForm, 'email');
        $translation = $this->createTranslation();
        $ungranted = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            fn () => $this->manager()->checkTranslation($ungranted, $customForm, $translation, new CustomFormTranslationInput('Contact')),
            fn () => $this->manager()->checkFieldTranslation($ungranted, $field, $translation, new CustomFormFieldTranslationInput('Email')),
        ] as $check) {
            try {
                $check();
                self::fail('Translations are voted like their custom form.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        $readOnly = $this->actor(self::ROLES, readOnly: true);
        foreach ([
            fn () => $this->manager()->updateTranslation($readOnly, $customForm, $translation, new CustomFormTranslationInput('Contact')),
            fn () => $this->manager()->updateFieldTranslation($readOnly, $field, $translation, new CustomFormFieldTranslationInput('Email')),
        ] as $update) {
            try {
                $update();
                self::fail('A read-only actor only checks.');
            } catch (ReadOnlyActorException) {
                $this->addToAssertionCount(1);
            }
        }

        $default = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($default);
        $actor = $this->actor(self::ROLES);
        self::assertSame(['translation'], $this->paths($this->manager()->checkTranslation($actor, $customForm, $default, new CustomFormTranslationInput('Contact'))->violations));
        self::assertSame(['translation'], $this->paths($this->manager()->checkFieldTranslation($actor, $field, $default, new CustomFormFieldTranslationInput('Email'))->violations));
        self::assertSame(0, $this->em()->getRepository(CustomFormTranslation::class)->count(['customForm' => $customForm->getId()]));
    }

    public function testTranslationIsTrimmedValidatedAndDeletedWhenEmpty(): void
    {
        $actor = $this->actor(self::ROLES);
        $customForm = $this->manager()->create($actor, $this->input());
        $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email', groupName: 'Identité'));
        $translation = $this->createTranslation();
        $path = sprintf('custom_forms/%s/translations/%s/', $customForm->getId(), $translation->getLocale());

        self::assertSame(['displayName', 'email', 'groupLabels[Unknown]'], $this->paths($this->manager()->checkTranslation(
            $actor,
            $this->reload($customForm),
            $translation,
            new CustomFormTranslationInput(str_repeat('a', 251), email: 'team@test.test, not-an-email', groupLabels: ['Unknown' => 'Other']),
        )->violations));

        $input = new CustomFormTranslationInput('  Contact us ', ' ', 'team@test.test', ['Identité' => ' Identity', 'Autre' => '']);
        $check = $this->manager()->checkTranslation($actor, $this->reload($customForm), $translation, $input);
        self::assertTrue($check->isValid());
        self::assertSame([
            $path.'displayName' => ['from' => null, 'to' => 'Contact us'],
            $path.'email' => ['from' => null, 'to' => 'team@test.test'],
            $path.'groupLabels' => ['from' => null, 'to' => ['Identité' => 'Identity']],
        ], $check->changes);
        self::assertSame(0, $this->em()->getRepository(CustomFormTranslation::class)->count(['customForm' => $customForm->getId()]), 'check has no effect');

        // The entity manager is cleared on reload: the translation is found again, managed.
        $saved = $this->manager()->updateTranslation($actor, $this->reload($customForm), $this->managed($translation), $input);
        self::assertNotNull($saved);
        $reloaded = $this->reload($customForm);
        self::assertSame('Contact us', $reloaded->getDisplayNameFor($translation));
        self::assertNull($reloaded->getTranslationFor($translation)?->getDescription());
        self::assertSame('Identity', $reloaded->getGroupLabelFor('Identité', $translation));
        self::assertSame([], $this->manager()->checkTranslation($actor, $reloaded, $translation, $input)->changes, 'nothing to change');

        self::assertNull($this->manager()->updateTranslation($actor, $reloaded, $translation, new CustomFormTranslationInput(' ', groupLabels: ['Identité' => ''])));
        self::assertSame(0, $this->em()->getRepository(CustomFormTranslation::class)->count(['customForm' => $customForm->getId()]), 'empty input deletes');
        self::assertFalse($this->reload($customForm)->isTranslated());
    }

    public function testSuccessMessageAndConfirmationSubjectAreTranslatedWithFallback(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input();
        $input->successMessage = ' Thanks! ';
        $input->confirmationEmailSubject = '';
        $customForm = $this->manager()->create($actor, $input);
        self::assertSame('Thanks!', $customForm->getSuccessMessage());
        self::assertNull($customForm->getConfirmationEmailSubject(), 'empty means the generic text');

        $translation = $this->createTranslation();
        $path = sprintf('custom_forms/%s/translations/%s/', $customForm->getId(), $translation->getLocale());
        $translated = new CustomFormTranslationInput(successMessage: ' Merci ! ', confirmationEmailSubject: 'Votre réponse');
        self::assertFalse($translated->isEmpty());
        self::assertSame([
            $path.'successMessage' => ['from' => null, 'to' => 'Merci !'],
            $path.'confirmationEmailSubject' => ['from' => null, 'to' => 'Votre réponse'],
        ], $this->manager()->checkTranslation($actor, $this->reload($customForm), $translation, $translated)->changes);
        self::assertCount(1, $this->manager()->checkTranslation($actor, $this->reload($customForm), $translation, new CustomFormTranslationInput(confirmationEmailSubject: str_repeat('a', 251)))->violations);

        $this->manager()->updateTranslation($actor, $this->reload($customForm), $this->managed($translation), $translated);
        $reloaded = $this->reload($customForm);
        self::assertSame('Merci !', $reloaded->getSuccessMessageFor($translation));
        self::assertSame('Votre réponse', $reloaded->getConfirmationEmailSubjectFor($translation));
        self::assertSame('Thanks!', $reloaded->getSuccessMessageFor(null));
        self::assertNull($reloaded->getConfirmationEmailSubjectFor(null));

        $this->manager()->updateTranslation($actor, $reloaded, $this->managed($translation), new CustomFormTranslationInput(successMessage: ' '));
        self::assertSame('Thanks!', $this->reload($customForm)->getSuccessMessageFor($translation), 'deleted translation falls back');
    }

    public function testFieldTranslationKeepsChoicesDistinctAndWarnsAboutUnusedLabels(): void
    {
        $actor = $this->actor(self::ROLES);
        $customForm = $this->manager()->create($actor, $this->input());
        $field = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Couleur', type: FieldType::ENUM_T, defaultValues: 'Rouge, Vert'));
        $translation = $this->createTranslation();

        $paths = fn (array $labels) => $this->paths($this->manager()->checkFieldTranslation($actor, $this->reloadField($field), $translation, new CustomFormFieldTranslationInput('Colour', choiceLabels: $labels))->violations);
        self::assertSame(['choiceLabels[Bleu]'], $paths(['Bleu' => 'Blue']));
        self::assertSame(['choiceLabels[Rouge]', 'choiceLabels[Vert]'], $paths(['Rouge' => 'Same', 'Vert' => 'Same']));
        self::assertSame(['choiceLabels[Rouge]'], $paths(['Rouge' => 'Vert']), 'a label equal to another untranslated choice');
        self::assertSame(['choiceLabels[Rouge]'], $this->paths($this->manager()->checkFieldTranslation(
            $actor,
            $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Nom', defaultValues: 'Rouge')),
            $translation,
            new CustomFormFieldTranslationInput(choiceLabels: ['Rouge' => 'Red']),
        )->violations), 'only choice fields have choice labels');

        $this->manager()->updateFieldTranslation($actor, $this->reloadField($field), $this->managed($translation), new CustomFormFieldTranslationInput(' Colour ', choiceLabels: ['Rouge' => 'Red', 'Vert' => 'Green']));
        self::assertSame(['Red' => 'Rouge', 'Green' => 'Vert'], $this->reloadField($field)->getChoicesFor($translation));

        // Renaming a translated choice keeps its label, unused, with a warning.
        $rename = new CustomFormFieldInput('Couleur', type: FieldType::ENUM_T, defaultValues: 'Rouge, Verte');
        $check = $this->manager()->checkUpdateField($actor, $this->reloadField($field), $rename);
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString('1', $check->warnings[0]);
        $this->manager()->updateField($actor, $this->reloadField($field), $rename);
        self::assertSame(['Red' => 'Rouge', 'Verte' => 'Verte'], $this->reloadField($field)->getChoicesFor($translation));

        // An input prefilled from the stored translation leaves the unused label out, so it can be saved.
        $prefilled = CustomFormFieldTranslationInput::fromTranslation($this->reloadField($field)->getTranslations()->first() ?: null);
        self::assertSame(['Rouge' => 'Red'], $prefilled->choiceLabels);
        self::assertCount(0, $this->manager()->checkFieldTranslation($actor, $this->reloadField($field), $translation, $prefilled)->violations);

        // Saving the translation again removes the unused label, with a warning.
        $input = new CustomFormFieldTranslationInput('Colour', choiceLabels: ['Rouge' => 'Red', 'Verte' => 'Green']);
        self::assertCount(1, $this->manager()->checkFieldTranslation($actor, $this->reloadField($field), $translation, $input)->warnings);
        $this->manager()->updateFieldTranslation($actor, $this->reloadField($field), $this->managed($translation), $input);
        self::assertSame(['Rouge' => 'Red', 'Verte' => 'Green'], $this->reloadField($field)->getTranslations()->first()?->getChoiceLabels());
    }

    public function testTranslationsAndAnswerLocaleArePersisted(): void
    {
        $translation = $this->createTranslation();
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $field = $this->createField($customForm, 'color');
        $customForm = $this->reload($customForm);
        $translation = $this->em()->find(Translation::class, $translation->getId());
        self::assertInstanceOf(Translation::class, $translation);
        self::assertFalse($customForm->isTranslated());
        $fieldTranslation = new CustomFormFieldTranslation($customForm->getFields()->first() ?: throw new \LogicException(), $translation);
        $fieldTranslation->setChoiceLabels(['Rouge' => 'Red']);
        $answer = $this->createAnswer($customForm);
        $answer->setLocale($translation->getLocale());
        $this->em()->flush();

        $customForm = $this->reload($customForm);
        self::assertTrue($customForm->isTranslated(), 'a field translation is enough');
        $answerId = $answer->getId();
        self::assertSame($translation->getLocale(), $this->em()->find(CustomFormAnswer::class, $answerId)?->getLocale());

        // Deleting the field deletes its translations; deleting the translation keeps the answers.
        $this->em()->remove($this->reloadField($field));
        $this->em()->flush();
        self::assertSame(0, $this->em()->getRepository(CustomFormFieldTranslation::class)->count(['translation' => $translation->getId()]));
        $this->em()->remove($this->em()->find(Translation::class, $translation->getId()) ?? throw new \LogicException());
        $this->em()->flush();
        $this->em()->clear();
        self::assertSame($translation->getLocale(), $this->em()->find(CustomFormAnswer::class, $answerId)?->getLocale());
    }

    public function testWebhookIsValidatedAndItsConfigurationIsNeverReported(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $this->createField($customForm, 'email');
        $customForm = $this->reload($customForm);
        $actor = $this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS']);

        try {
            $this->manager()->checkUpdateWebhook($this->actor(self::ROLES), $customForm, new CustomFormWebhookInput());
            self::fail('Configuring a webhook requires ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(['provider'], $this->paths($this->manager()->checkUpdateWebhook($actor, $customForm, new CustomFormWebhookInput(true))->violations));
        self::assertSame(['provider'], $this->paths($this->manager()->checkUpdateWebhook($actor, $customForm, new CustomFormWebhookInput(false, 'unknown'))->violations));
        self::assertSame(['extraConfig[url]', 'fieldMapping[email]', 'fieldMapping[phone]'], $this->paths($this->manager()->checkUpdateWebhook(
            $actor,
            $customForm,
            new CustomFormWebhookInput(true, 'generic_http', ['phone' => 'phone', 'email' => 'e mail']),
        )->violations));

        $input = new CustomFormWebhookInput(true, 'generic_http', ['email' => 'email_address'], [
            'url' => 'https://crm.test/hook',
            'auth_header' => 'Bearer secret-token-'.$this->prefix,
        ]);
        $check = $this->manager()->checkUpdateWebhook($actor, $customForm, $input);
        self::assertTrue($check->isValid());
        self::assertSame(['from' => null, 'to' => null], $check->changes['custom_forms/'.$customForm->getId().'/webhookExtraConfig/auth_header']);
        $serialized = (string) json_encode($check);
        self::assertStringNotContainsString('secret-token', $serialized);
        self::assertStringNotContainsString('crm.test', $serialized);
        self::assertFalse($this->reload($customForm)->isWebhookEnabled(), 'check has no effect');

        $this->manager()->updateWebhook($actor, $this->reload($customForm), $input);
        $customForm = $this->reload($customForm);
        self::assertTrue($customForm->isWebhookEnabled());
        self::assertSame(['email' => 'email_address'], $customForm->getWebhookFieldMapping());
        self::assertSame('https://crm.test/hook', $customForm->getWebhookExtraConfig()['url'] ?? null);

        // A stored mapping of a field removed since is dropped on save, never refused.
        $customForm->setWebhookFieldMapping(['email' => 'email_address', 'removed' => 'old']);
        $this->em()->flush();
        $stale = new CustomFormWebhookInput(false, 'generic_http', ['email' => 'email_address', 'removed' => 'old']);
        self::assertTrue($this->manager()->checkUpdateWebhook($actor, $customForm, $stale)->isValid());
        $this->manager()->updateWebhook($actor, $customForm, $stale);
        $customForm = $this->reload($customForm);
        self::assertFalse($customForm->isWebhookEnabled());
        self::assertSame(['email' => 'email_address'], $customForm->getWebhookFieldMapping());
    }

    public function testSwitchingTheWebhookProviderReplacesItsConfiguration(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $this->createField($customForm, 'email');
        $actor = $this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS']);
        $this->manager()->updateWebhook($actor, $this->reload($customForm), new CustomFormWebhookInput(true, 'generic_http', ['email' => 'email_address'], [
            'url' => 'https://crm.test/hook',
            'auth_header' => 'Bearer secret-token-'.$this->prefix,
        ]));

        // The required configuration of the new provider is checked, whatever the previous one held.
        self::assertSame(['extraConfig[list_id]'], $this->paths($this->manager()->checkUpdateWebhook(
            $actor,
            $this->reload($customForm),
            new CustomFormWebhookInput(true, 'brevo', ['email' => 'email'], ['url' => 'https://crm.test/hook']),
        )->violations));

        $input = new CustomFormWebhookInput(true, 'brevo', ['email' => 'email'], ['list_id' => '12']);
        $check = $this->manager()->checkUpdateWebhook($actor, $this->reload($customForm), $input);
        self::assertTrue($check->isValid());
        $path = 'custom_forms/'.$customForm->getId().'/';
        self::assertSame(['from' => 'generic_http', 'to' => 'brevo'], $check->changes[$path.'webhookProvider']);
        self::assertSame(['from' => null, 'to' => null], $check->changes[$path.'webhookExtraConfig/auth_header']);
        self::assertSame(['from' => null, 'to' => null], $check->changes[$path.'webhookExtraConfig/list_id']);
        self::assertStringNotContainsString('secret-token', (string) json_encode($check));

        $this->manager()->updateWebhook($actor, $this->reload($customForm), $input);
        $customForm = $this->reload($customForm);
        self::assertSame('brevo', $customForm->getWebhookProvider());
        self::assertSame(['list_id' => '12'], $customForm->getWebhookExtraConfig(), 'no credential of the previous provider is kept');
        self::assertSame(['email' => 'email'], $customForm->getWebhookFieldMapping());
    }

    public function testChangingTheWebhookUrlForgetsItsCredential(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS']);
        $stored = ['url' => 'https://crm.test/hook', 'method' => 'PUT', 'auth_header' => 'Bearer secret-token'];
        $moved = ['url' => 'https://other.test/hook'] + $stored;
        $configurations = [
            'nothing changes' => [$stored, [], $stored],
            'another method' => [['method' => 'POST'] + $stored, [], ['method' => 'POST'] + $stored],
            'another URL' => [$moved, [], ['url' => 'https://other.test/hook', 'method' => 'PUT']],
            // As a dry run would otherwise tell whether a URL is the stored one.
            'stored URL given again' => [$stored, ['url'], ['url' => 'https://crm.test/hook', 'method' => 'PUT']],
            'another credential' => [['auth_header' => 'Bearer new'] + $moved, [], ['auth_header' => 'Bearer new'] + $moved],
            'stored credential given again' => [$moved, ['url', 'auth_header'], $moved],
        ];

        foreach ($configurations as $case => [$given, $givenKeys, $expected]) {
            $entity = $this->reload($customForm);
            $entity->setWebhookProvider('generic_http')->setWebhookExtraConfig($stored);
            $this->em()->flush();
            $input = new CustomFormWebhookInput(true, 'generic_http', [], $given, $givenKeys);
            $changes = $this->manager()->checkUpdateWebhook($actor, $entity, $input)->changes;
            self::assertSame(
                isset($expected['auth_header']) && 'Bearer new' !== $expected['auth_header'] && !\in_array('auth_header', $givenKeys, true),
                !isset($changes['custom_forms/'.$customForm->getId().'/webhookExtraConfig/auth_header']),
                $case,
            );
            $this->manager()->updateWebhook($actor, $entity, $input);
            self::assertEquals($expected, $this->reload($customForm)->getWebhookExtraConfig(), $case);
        }

        // Nor is it kept for another provider, or none.
        $entity = $this->reload($customForm);
        $entity->setWebhookExtraConfig($stored);
        $this->em()->flush();
        $this->manager()->updateWebhook($actor, $entity, new CustomFormWebhookInput(true, 'brevo', [], ['list_id' => '12'] + $stored));
        self::assertSame(['list_id' => '12'], $this->reload($customForm)->getWebhookExtraConfig());
    }

    /**
     * The back-office form never shows a stored credential: an empty field keeps it.
     */
    public function testWebhookFormHidesTheCredential(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor([...self::ROLES, 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS']);
        $stored = ['url' => 'https://crm.test/hook', 'method' => null, 'auth_header' => 'Bearer secret-token'];
        $submit = function (array $extraConfig) use ($customForm, $actor, $stored): ?array {
            $entity = $this->reload($customForm);
            $entity->setWebhookProvider('generic_http')->setWebhookExtraConfig($stored);
            $this->em()->flush();
            $input = CustomFormWebhookInput::fromCustomForm($entity);
            $form = static::getContainer()->get(FormFactoryInterface::class)->create(CustomFormWebhookType::class, $input, [
                'custom_form' => $entity,
                'csrf_protection' => false,
            ]);
            self::assertStringNotContainsString('secret-token', static::getContainer()->get(Environment::class)->createTemplate('{{ form(form) }}')->render(['form' => $form->createView()]));
            $form->submit(['webhookProvider' => 'generic_http', 'webhookExtraConfig' => $extraConfig]);
            self::assertTrue($form->isValid(), (string) $form->getErrors(true));
            $this->manager()->updateWebhook($actor, $entity, $input);

            return array_filter($this->reload($customForm)->getWebhookExtraConfig() ?? []);
        };

        self::assertSame(array_filter($stored), $submit(['url' => 'https://crm.test/hook', 'auth_header' => '']));
        self::assertSame(['url' => 'https://other.test'], $submit(['url' => 'https://other.test', 'auth_header' => '']));
        self::assertSame(
            ['url' => 'https://other.test', 'auth_header' => 'Bearer secret-token'],
            $submit(['url' => 'https://other.test', 'auth_header' => 'Bearer secret-token']),
        );
        self::assertSame(['url' => 'https://crm.test/hook'], $submit(['url' => 'https://crm.test/hook', 'auth_header' => '', 'remove_auth_header' => '1']));
    }

    public function testPrivateAttachmentsAreKeptWhenTheDeletionIsRolledBack(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $field = $this->createField($customForm, 'file');
        $answer = $this->createAnswer($customForm);
        $folder = DocumentFolderGenerator::generateFolderName();
        $path = 'private://'.$folder.'/attachment.txt';
        $this->storage()->write($path, 'plain text');
        $document = new Document();
        $document->setPrivate(true);
        $document->setFolder($folder);
        $document->setFilename('attachment.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $value = (new CustomFormFieldAttribute())->setValue('');
        $value->setCustomFormAnswer($answer);
        $value->setCustomFormField($field);
        $value->getDocuments()->add($document);
        $this->em()->persist($value);
        $this->em()->flush();
        $documentId = (int) $document->getId();
        $this->created[] = [Document::class, $documentId];
        $actor = $this->actor(self::DELETE_ROLES);

        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $customForm): void {
                $this->manager()->delete($actor, $this->reload($customForm));
                $this->em()->flush();
                throw new \RuntimeException('Simulated failure after the deletion.');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated failure after the deletion.', $exception->getMessage());
        }
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull($this->em()->find(Document::class, $documentId), 'the attachment row is kept');
        self::assertTrue($this->storage()->fileExists($path), 'the private file is kept');

        $this->manager()->delete($actor, $this->reload($customForm));
        $this->em()->clear();
        self::assertNull($this->em()->find(Document::class, $documentId));
        self::assertFalse($this->storage()->fileExists($path), 'removed once committed');
        $this->storage()->deleteDirectory('private://'.$folder);
    }

    public function testBackofficeBulkDeletionIsAllOrNothing(): void
    {
        $empty = $this->manager()->create($this->actor(self::ROLES), $this->input($this->prefix.' empty'));
        $answered = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $this->createAnswer($answered);
        $this->client->loginUser($this->createUser(self::ROLES), 'main');

        // Deleting a custom form that has answers requires the deletion role, from its page as in bulk.
        $this->client->request('GET', '/rz-admin/custom-forms/delete/'.$answered->getId());
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/rz-admin/custom-forms');
        $token = (string) $crawler->filter('input[name="bulk-delete[_token]"]')->attr('value');
        $this->client->request('POST', '/rz-admin/custom-forms/bulk-delete', [
            'bulk-delete' => ['id' => json_encode([$empty->getId(), $answered->getId()]), '_token' => $token],
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(CustomForm::class, $empty->getId()));
        self::assertNotNull($this->em()->find(CustomForm::class, $answered->getId()));

        $this->client->loginUser($this->createUser(self::DELETE_ROLES), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/delete/'.$answered->getId());
        self::assertSelectorExists('.uk-alert-warning');
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects('/rz-admin/custom-forms');
        $this->em()->clear();
        self::assertNull($this->em()->find(CustomForm::class, $answered->getId()));
    }

    public function testFieldNameIsDerivedOnceAndMadeUnique(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor(self::ROLES);

        $email = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email', type: FieldType::EMAIL_T));
        self::assertSame('email', $email->getName());
        $check = $this->manager()->checkUpdateField($actor, $email, new CustomFormFieldInput('Courriel', type: FieldType::EMAIL_T));
        self::assertTrue($check->isValid());
        self::assertSame('Email', $this->reloadField($email)->getLabel(), 'check has no effect');

        $this->manager()->updateField($actor, $this->reloadField($email), new CustomFormFieldInput('Courriel', type: FieldType::EMAIL_T));
        self::assertSame(['Courriel', 'email'], [$this->reloadField($email)->getLabel(), $this->reloadField($email)->getName()]);

        // Labels giving a used name get a numeric suffix, instead of a database error.
        $second = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email'));
        $third = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('EMAIL'));
        self::assertSame(['email2', 'email3'], [$second->getName(), $third->getName()]);
        // Answers are exported by label: a label is used once per custom form.
        self::assertSame(['label'], $this->paths($this->manager()->checkCreateField($actor, $this->reload($customForm), new CustomFormFieldInput('Courriel'))->violations));
        self::assertTrue($this->manager()->checkUpdateField($actor, $this->reloadField($second), new CustomFormFieldInput('Email'))->isValid());

        // An explicit name must be unused; a type must be one of the custom form field types.
        self::assertSame(['label', 'name', 'type'], $this->paths($this->manager()->checkUpdateField(
            $actor,
            $this->reloadField($third),
            new CustomFormFieldInput('Email', type: FieldType::JSON_T, name: 'email2'),
        )->violations));
        self::assertSame(['label'], $this->paths($this->manager()->checkCreateField($actor, $this->reload($customForm), new CustomFormFieldInput(''))->violations));
        $phone = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Phone', name: 'phone'));
        self::assertSame('phone', $phone->getName());
    }

    public function testFieldDeletionAndTypeChangeWarnAboutAnswerValues(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $field = $this->createField($customForm, 'email');
        $answer = $this->createAnswer($customForm);
        $value = (new CustomFormFieldAttribute())->setValue('someone@test.test');
        $value->setCustomFormAnswer($this->em()->find(CustomFormAnswer::class, $answer->getId()) ?? $answer);
        $value->setCustomFormField($this->em()->find(CustomFormField::class, $field->getId()) ?? $field);
        $this->em()->persist($value);
        $this->em()->flush();
        $field = $this->reloadField($field);

        self::assertCount(1, $this->manager()->checkUpdateField($this->actor(self::ROLES), $field, new CustomFormFieldInput('email', type: FieldType::TEXT_T))->warnings);
        self::assertSame([], $this->manager()->checkUpdateField($this->actor(self::ROLES), $field, new CustomFormFieldInput('email'))->warnings);
        try {
            $this->manager()->checkDeleteField($this->actor(self::ROLES), $field);
            self::fail('Deleting a field requires ROLE_ACCESS_CUSTOMFORMS_DELETE.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        $check = $this->manager()->checkDeleteField($this->actor(self::DELETE_ROLES), $field);
        self::assertCount(1, $check->warnings);
        self::assertStringNotContainsString('someone', (string) json_encode($check));

        $id = $field->getId();
        $this->manager()->deleteField($this->actor(self::DELETE_ROLES), $field);
        $this->em()->clear();
        self::assertNull($this->em()->find(CustomFormField::class, $id));
        self::assertSame(0, $this->em()->getRepository(CustomFormFieldAttribute::class)->count(['customFormAnswer' => $answer->getId()]));
    }

    public function testFieldsAreOrderedWithinTheirCustomForm(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $other = $this->manager()->create($this->actor(self::ROLES), $this->input($this->prefix.' other'));
        $a = $this->createField($customForm, 'a');
        $b = $this->createField($customForm, 'b');
        $c = $this->createField($customForm, 'c');
        $foreign = $this->createField($other, 'foreign');
        $actor = $this->actor(self::ROLES);

        try {
            $this->manager()->checkMoveField($this->actor(['ROLE_BACKEND_USER']), $this->reloadField($c), PositionPlacement::first());
            self::fail('Ordering fields requires EDIT on the custom form.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(['position'], $this->paths($this->manager()->checkMoveField($actor, $this->reloadField($c), PositionPlacement::after($this->reloadField($foreign)))->violations));
        self::assertSame(['position'], $this->paths($this->manager()->checkMoveField($actor, $this->reloadField($c), PositionPlacement::before($this->reloadField($c)))->violations));

        $this->manager()->moveField($actor, $this->reloadField($c), PositionPlacement::first());
        self::assertSame(['c', 'a', 'b'], $this->reload($customForm)->getFieldsNames());
        $field = $this->reloadField($a);
        $reference = $this->em()->find(CustomFormField::class, $b->getId());
        self::assertInstanceOf(CustomFormField::class, $reference);
        $this->manager()->moveField($actor, $field, PositionPlacement::after($reference));
        self::assertSame(['c', 'b', 'a'], $this->reload($customForm)->getFieldsNames());
        $field = $this->reloadField($c);
        $this->manager()->moveField($actor, $field, PositionPlacement::last());
        $positions = array_map(fn (CustomFormField $f) => $f->getPosition(), $this->reload($customForm)->getFields()->toArray());
        self::assertSame(['b', 'a', 'c'], $this->reload($customForm)->getFieldsNames());
        self::assertSame([1.0, 2.0, 3.0], $positions);
    }

    public function testMovingAFieldCanChangeItsGroup(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor(self::ROLES);
        $a = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('a', groupName: 'Identity'));
        $b = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('b'));
        $path = sprintf('custom_form_fields/%d/groupName', $b->getId());

        self::assertArrayNotHasKey($path, $this->manager()->checkMoveField($actor, $this->reloadField($b), PositionPlacement::first())->changes, 'null keeps the group');
        self::assertSame(['groupName'], $this->paths($this->manager()->checkMoveField($actor, $this->reloadField($b), PositionPlacement::first(), str_repeat('g', 251))->violations));
        $field = $this->reloadField($b);
        $reference = $this->em()->find(CustomFormField::class, $a->getId());
        self::assertInstanceOf(CustomFormField::class, $reference);
        $check = $this->manager()->checkMoveField($actor, $field, PositionPlacement::before($reference), ' Identity ');
        self::assertSame(['from' => null, 'to' => 'Identity'], $check->changes[$path]);

        $this->manager()->moveField($actor, $field, PositionPlacement::before($reference), ' Identity ');
        self::assertSame(['b', 'a'], $this->reload($customForm)->getFieldsNames());
        self::assertSame('Identity', $this->reloadField($b)->getGroupName());

        $this->manager()->moveField($actor, $this->reloadField($b), PositionPlacement::last(), '');
        self::assertSame(['a', 'b'], $this->reload($customForm)->getFieldsNames());
        self::assertNull($this->reloadField($b)->getGroupName(), 'an empty group name moves the field out of any group');
        self::assertSame('Identity', $this->reloadField($a)->getGroupName());
    }

    public function testNewFieldIsPlacedAfterTheLastOne(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor(self::DELETE_ROLES);
        foreach (['a', 'b', 'c'] as $label) {
            $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput($label));
        }
        $b = $this->reload($customForm)->getFields()->get(1);
        self::assertInstanceOf(CustomFormField::class, $b);
        // Deleting a field leaves a gap: positions 1 and 3.
        $this->manager()->deleteField($actor, $b);

        $d = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('d'));

        self::assertSame(4.0, $d->getPosition());
        self::assertSame(['a', 'c', 'd'], $this->reload($customForm)->getFieldsNames());
        self::assertSame(5.0, (new CustomFormHandler($this->em()))->setCustomForm($this->reload($customForm))->cleanFieldsPositions(false));
    }

    public function testPersistedFieldNameIsNeverRenamed(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor(self::ROLES);
        $field = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email'));
        $stored = $this->reload($customForm);
        $stored->setWebhookFieldMapping(['email' => 'email_address']);
        $this->em()->flush();

        // The name keys the webhook mapping and the submitted answers: it is frozen once saved.
        self::assertSame(['name'], $this->paths($this->manager()->checkUpdateField($actor, $this->reloadField($field), new CustomFormFieldInput('Email', name: 'courriel'))->violations));
        try {
            $this->manager()->updateField($actor, $this->reloadField($field), new CustomFormFieldInput('Courriel', name: 'courriel'));
            self::fail('A persisted field must not be renamed.');
        } catch (ValidationFailedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(['email', ['email' => 'email_address']], [$this->reloadField($field)->getName(), $this->reload($customForm)->getWebhookFieldMapping()]);

        // Its own name is still accepted.
        $this->manager()->updateField($actor, $this->reloadField($field), new CustomFormFieldInput('Courriel', name: 'email'));
        self::assertSame(['Courriel', 'email'], [$this->reloadField($field)->getLabel(), $this->reloadField($field)->getName()]);
    }

    public function testDeletedFieldLeavesTheWebhookMapping(): void
    {
        $customForm = $this->manager()->create($this->actor(self::ROLES), $this->input());
        $actor = $this->actor(self::DELETE_ROLES);
        $email = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email'));
        $phone = $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Phone'));
        $stored = $this->reload($customForm);
        $stored->setWebhookFieldMapping(['email' => 'email_address', 'phone' => 'phone_number']);
        $this->em()->flush();

        // Through the manager (explicit removal)...
        $this->manager()->deleteField($actor, $this->reloadField($email));
        self::assertSame(['phone' => 'phone_number'], $this->reload($customForm)->getWebhookFieldMapping());
        // ...and through the ORM alone (orphan removal).
        $stored = $this->reload($customForm);
        $field = $this->em()->find(CustomFormField::class, $phone->getId());
        self::assertInstanceOf(CustomFormField::class, $field);
        $stored->removeField($field);
        $this->em()->flush();
        self::assertSame([], $this->reload($customForm)->getWebhookFieldMapping());

        // A new field of the same name is not mapped by a previous one.
        $this->manager()->createField($actor, $this->reload($customForm), new CustomFormFieldInput('Email'));
        self::assertSame([], $this->reload($customForm)->getWebhookFieldMapping());
    }

    public function testEmbeddedChangesPurgeTheCacheOnceCommitted(): void
    {
        $actor = $this->actor(self::DELETE_ROLES);
        $translation = $this->createTranslation();
        $purges = self::collectEvents(CachePurgeRequestEvent::class);
        $customForm = $this->manager()->create($actor, $this->input());
        self::assertCount(0, $purges, 'a new custom form is not embedded yet');

        $runner = static::getContainer()->get(TransactionRunner::class);
        $runner->run(function () use ($actor, $customForm, $purges): void {
            $this->manager()->update($actor, $customForm, $this->input($this->prefix.' Renamed'));
            $this->manager()->createField($actor, $customForm, new CustomFormFieldInput('Email'));
            self::assertCount(0, $purges, 'not before the commit');
        });
        self::assertCount(1, $purges, 'once per transaction');

        try {
            $runner->run(function () use ($actor, $customForm): void {
                $this->manager()->update($actor, $customForm, $this->input($this->prefix.' Rolled back'));
                throw new \RuntimeException('Simulated failure.');
            });
        } catch (\RuntimeException) {
        }
        self::assertCount(1, $purges, 'not when rolled back');
        static::getContainer()->get('doctrine')->resetManager();

        $field = $this->reload($customForm)->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $field);
        foreach ([
            fn () => $this->manager()->updateTranslation($actor, $this->reload($customForm), $this->managed($translation), new CustomFormTranslationInput('Contact')),
            fn () => $this->manager()->updateField($actor, $this->reloadField($field), new CustomFormFieldInput('Courriel')),
            fn () => $this->manager()->updateFieldTranslation($actor, $this->reloadField($field), $this->managed($translation), new CustomFormFieldTranslationInput('Email')),
            fn () => $this->manager()->moveField($actor, $this->reloadField($field), PositionPlacement::last()),
            fn () => $this->manager()->deleteField($actor, $this->reloadField($field)),
            fn () => $this->manager()->delete($actor, $this->reload($customForm)),
        ] as $i => $change) {
            $change();
            self::assertCount(2 + $i, $purges);
        }
    }

    private function input(?string $displayName = null, ?string $email = 'contact@test.test', ?string $color = '#000000', ?CustomFormRetentionTime $retentionTime = null): CustomFormInput
    {
        return new CustomFormInput($displayName ?? $this->prefix.' Contact', email: $email, retentionTime: $retentionTime, color: $color);
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }
        sort($paths);

        return $paths;
    }

    private function reload(CustomForm $customForm): CustomForm
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(CustomForm::class, $customForm->getId());
        self::assertInstanceOf(CustomForm::class, $reloaded);

        return $reloaded;
    }

    private function reloadField(CustomFormField $field): CustomFormField
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(CustomFormField::class, $field->getId());
        self::assertInstanceOf(CustomFormField::class, $reloaded);

        return $reloaded;
    }

    private function createField(CustomForm $customForm, string $label): CustomFormField
    {
        $field = new CustomFormField();
        $field->setLabel($label);
        $field->setCustomForm($this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm);
        $this->em()->persist($field);
        $this->em()->flush();

        return $field;
    }

    private function createAnswer(CustomForm $customForm): CustomFormAnswer
    {
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm);
        $answer->setIp('192.0.2.'.random_int(1, 254));
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);
        $this->em()->flush();

        return $answer;
    }

    private function managed(Translation $translation): Translation
    {
        return $this->em()->find(Translation::class, $translation->getId()) ?? throw new \LogicException('Translation not found.');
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
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-actor-'.uniqid());
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): CustomFormManager
    {
        return static::getContainer()->get(CustomFormManager::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
