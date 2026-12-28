<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldTranslation;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;

/**
 * Translated custom form values fall back value by value to the default translation ones, never read the
 * translations for the default translation, and are copied with their custom form or field.
 */
final class CustomFormTranslationTest extends TestCase
{
    public function testCustomFormValuesFallBackValueByValue(): void
    {
        $customForm = $this->customForm();
        $english = $this->translation('en');
        self::assertFalse($customForm->isTranslated());
        self::assertNull($customForm->getTranslationFor($english));
        self::assertSame('Contact', $customForm->getDisplayNameFor($english));

        (new CustomFormTranslation($customForm, $english))
            ->setDisplayName('Contact us')
            ->setDescription('')
            ->setGroupLabels(['Identité' => 'Identity', 'Adresse' => '']);

        self::assertTrue($customForm->isTranslated());
        self::assertSame('Contact us', $customForm->getDisplayNameFor($english));
        self::assertSame('Base description', $customForm->getDescriptionFor($english), 'empty falls back');
        self::assertSame('team@test.test', $customForm->getEmailFor($english), 'null falls back');
        self::assertSame('Identity', $customForm->getGroupLabelFor('Identité', $english));
        self::assertSame('Adresse', $customForm->getGroupLabelFor('Adresse', $english));
        self::assertSame('Autre', $customForm->getGroupLabelFor('Autre', $english));
        self::assertSame('Contact', $customForm->getDisplayNameFor($this->translation('de')), 'other locale');
        self::assertSame('Contact', $customForm->getDisplayNameFor(null));
    }

    public function testSuccessMessageAndConfirmationSubjectFallBack(): void
    {
        $customForm = $this->customForm();
        $english = $this->translation('en');
        self::assertNull($customForm->getSuccessMessageFor($english), 'no message: generic one');
        self::assertNull($customForm->getConfirmationEmailSubjectFor($english));

        $customForm->setSuccessMessage('Merci')->setConfirmationEmailSubject('Votre réponse');
        $customFormTranslation = (new CustomFormTranslation($customForm, $english))->setSuccessMessage('Thanks')->setConfirmationEmailSubject('');
        self::assertSame('Thanks', $customForm->getSuccessMessageFor($english));
        self::assertSame('Votre réponse', $customForm->getConfirmationEmailSubjectFor($english), 'empty falls back');
        self::assertSame('Merci', $customForm->getSuccessMessageFor(null));
        self::assertSame('Thanks', (clone $customFormTranslation)->getSuccessMessage(), 'copied with the translation');
    }

    public function testDefaultTranslationNeverReadsTheTranslations(): void
    {
        $customForm = $this->customForm();
        $field = $this->field($customForm);
        $untouchable = new class extends ArrayCollection {
            public function findFirst(\Closure $p): mixed
            {
                throw new \LogicException('The translations must not be read.');
            }
        };
        foreach ([$customForm, $field] as $entity) {
            $property = new \ReflectionProperty($entity, 'translations');
            $property->setValue($entity, $untouchable);
        }
        $default = $this->translation('fr', true);

        self::assertSame('Contact', $customForm->getDisplayNameFor($default));
        self::assertSame('team@test.test', $customForm->getEmailFor($default));
        self::assertSame('Identité', $customForm->getGroupLabelFor('Identité', $default));
        self::assertSame('Couleur', $field->getLabelFor($default));
        self::assertSame(['Rouge' => 'Rouge', 'Vert' => 'Vert'], $field->getChoicesFor(null));
    }

    public function testFieldValuesAndChoicesFallBackValueByValue(): void
    {
        $field = $this->field($this->customForm());
        $english = $this->translation('en');
        self::assertSame(['Rouge' => 'Rouge', 'Vert' => 'Vert'], $field->getChoicesFor($english));

        (new CustomFormFieldTranslation($field, $english))
            ->setLabel('Colour')
            ->setPlaceholder('')
            ->setChoiceLabels(['Vert' => 'Green', 'Bleu' => 'Blue', 'Rouge' => '']);

        self::assertTrue($field->getCustomForm()->isTranslated(), 'a field translation is enough');
        self::assertSame('Colour', $field->getLabelFor($english));
        self::assertSame('Choisir', $field->getPlaceholderFor($english));
        self::assertNull($field->getDescriptionFor($english));
        self::assertSame(['Rouge' => 'Rouge', 'Green' => 'Vert'], $field->getChoicesFor($english), 'ordered, orphan label ignored');
    }

    public function testCollidingChoiceLabelsFallBackToTheDefaultChoices(): void
    {
        $field = $this->field($this->customForm());
        $english = $this->translation('en');
        $fieldTranslation = (new CustomFormFieldTranslation($field, $english))->setChoiceLabels(['Rouge' => 'Same', 'Vert' => 'Same']);
        self::assertSame(['Rouge' => 'Rouge', 'Vert' => 'Vert'], $field->getChoicesFor($english), 'duplicate translated labels');

        $fieldTranslation->setChoiceLabels(['Rouge' => 'Vert']);
        self::assertSame(['Rouge' => 'Rouge', 'Vert' => 'Vert'], $field->getChoicesFor($english), 'translated label equal to another choice');
    }

    public function testCloneCopiesTranslations(): void
    {
        $customForm = $this->customForm();
        $customForm->setId(1);
        $field = $this->field($customForm);
        $field->setId(2);
        $english = $this->translation('en');
        (new CustomFormTranslation($customForm, $english))->setDisplayName('Contact us')->setId(3);
        (new CustomFormFieldTranslation($field, $english))->setLabel('Colour')->setId(4);

        $copy = clone $customForm;
        $copyField = $copy->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $copyField);
        $copyTranslation = $copy->getTranslationFor($english);
        $copyFieldTranslation = $copyField->getTranslationFor($english);

        self::assertNotNull($copyTranslation);
        self::assertNotNull($copyFieldTranslation);
        self::assertNotSame($customForm->getTranslationFor($english), $copyTranslation);
        self::assertSame($copy, $copyTranslation->getCustomForm());
        self::assertNull($copyTranslation->getId());
        self::assertSame('Contact us', $copy->getDisplayNameFor($english), 'translated name is not suffixed');
        self::assertNotSame($field->getTranslationFor($english), $copyFieldTranslation);
        self::assertSame($copyField, $copyFieldTranslation->getCustomFormField());
        self::assertNull($copyFieldTranslation->getId());
        self::assertCount(1, $customForm->getTranslations(), 'source is left untouched');
        self::assertSame($customForm, $customForm->getTranslationFor($english)?->getCustomForm());
    }

    private function customForm(): CustomForm
    {
        return (new CustomForm())
            ->setDisplayName('Contact')
            ->setDescription('Base description')
            ->setEmail('team@test.test');
    }

    private function field(CustomForm $customForm): CustomFormField
    {
        $field = new CustomFormField();
        $field->setLabel('Couleur');
        $field->setPlaceholder('Choisir');
        $field->setDefaultValues('Rouge, Vert');
        $field->setCustomForm($customForm);

        return $field;
    }

    private function translation(string $locale, bool $default = false): Translation
    {
        return (new Translation())->setLocale($locale)->setDefaultTranslation($default);
    }
}
