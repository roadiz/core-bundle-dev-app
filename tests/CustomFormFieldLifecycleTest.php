<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class CustomFormFieldLifecycleTest extends KernelTestCase
{
    private ?int $customFormId = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->customFormId) {
            // Fields are deleted by the custom_form_id ON DELETE CASCADE.
            $this->em()->getConnection()->delete('custom_forms', ['id' => $this->customFormId]);
        }

        parent::tearDown();
    }

    public function testNewFieldIsPlacedAfterTheLastPositionDespiteGaps(): void
    {
        $customForm = $this->createCustomForm([1.0, 2.0, 5.0]);

        $field = (new CustomFormField())->setLabel('Appended');
        $field->setCustomForm($customForm);
        $this->em()->persist($field);
        $this->em()->flush();

        self::assertSame(6.0, $field->getPosition());
    }

    public function testNewFieldCannotTakeTheFrozenNameOfARenamedField(): void
    {
        $customForm = $this->createCustomForm([1.0]);
        $renamed = $customForm->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $renamed);
        $renamed->setLabel('Renamed');
        $this->em()->flush();

        // The renamed field kept the technical name "field0".
        $field = (new CustomFormField())->setLabel('Field 0');
        $field->setCustomForm($customForm);

        $violations = static::getContainer()->get(ValidatorInterface::class)->validate($field);
        self::assertGreaterThan(0, $violations->count());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function fieldDeletionProvider(): iterable
    {
        yield 'entity manager remove' => [false];
        yield 'orphan removal' => [true];
    }

    /**
     * @dataProvider fieldDeletionProvider
     */
    public function testDeletedFieldLeavesTheWebhookMapping(bool $asOrphan): void
    {
        $this->deleteMappedField($asOrphan);

        self::assertSame(['field1' => 'second'], $this->reloadCustomForm()->getWebhookFieldMapping());
    }

    public function testNewFieldDoesNotInheritTheMappingOfADeletedFieldOfTheSameName(): void
    {
        $this->deleteMappedField(true);
        // A later request: the deletion must have been saved by its own flush.
        $customForm = $this->reloadCustomForm();

        $field = (new CustomFormField())->setLabel('Field 0');
        $field->setCustomForm($customForm);
        $this->em()->persist($field);
        $this->em()->flush();

        self::assertSame('field0', $field->getName());
        self::assertArrayNotHasKey('field0', $this->reloadCustomForm()->getWebhookFieldMapping() ?? []);
    }

    private function deleteMappedField(bool $asOrphan): void
    {
        $customForm = $this->createCustomForm([1.0, 2.0]);
        $customForm->setWebhookFieldMapping(['field0' => 'first', 'field1' => 'second']);
        $this->em()->flush();

        $deleted = $customForm->getFields()->filter(fn (CustomFormField $field) => 'field0' === $field->getName())->first();
        self::assertInstanceOf(CustomFormField::class, $deleted);
        if ($asOrphan) {
            $customForm->removeField($deleted);
        } else {
            $this->em()->remove($deleted);
        }
        $this->em()->flush();
    }

    private function reloadCustomForm(): CustomForm
    {
        $this->em()->clear();

        return $this->em()->find(CustomForm::class, $this->customFormId) ?? throw new \RuntimeException('Custom form not found.');
    }

    /**
     * @param list<float> $positions
     */
    private function createCustomForm(array $positions): CustomForm
    {
        $em = $this->em();
        $token = bin2hex(random_bytes(4));
        $customForm = (new CustomForm())->setName('lifecycle-'.$token);
        $customForm->setDisplayName('Lifecycle '.$token);
        $em->persist($customForm);
        foreach ($positions as $i => $position) {
            $field = (new CustomFormField())->setLabel('Field '.$i);
            $field->setPosition($position);
            $field->setCustomForm($customForm);
            $em->persist($field);
        }
        $em->flush();
        $this->customFormId = (int) $customForm->getId();
        $em->clear();

        // Reload as the back-office does, with fields read from the database.
        return $em->find(CustomForm::class, $this->customFormId) ?? throw new \RuntimeException('Custom form not found.');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
