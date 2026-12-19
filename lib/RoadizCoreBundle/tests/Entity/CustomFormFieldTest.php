<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Entity;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;

final class CustomFormFieldTest extends TestCase
{
    public function testNameFollowsLabelUntilFieldIsSaved(): void
    {
        $field = new CustomFormField();
        $field->setLabel('First name');
        $field->setLabel('Given name');

        $this->assertSame('given_name', $field->getName());
    }

    public function testRenamingLabelOfSavedFieldKeepsItsName(): void
    {
        $field = new CustomFormField();
        $field->setLabel('First name');
        $field->setId(12);

        // Webhook mappings, answers and exports refer to the technical name.
        $field->setLabel('Given name');

        $this->assertSame('Given name', $field->getLabel());
        $this->assertSame('first_name', $field->getName());
    }
}
