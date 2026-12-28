<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\EntityHandler;

use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\EntityHandler\CustomFormFieldHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Handlers hold the entity they work on: the container must build one per usage, or a long-running
 * worker would hand the entity of a previous request to the next caller.
 */
final class HandlerFactoryTest extends KernelTestCase
{
    public function testEachCallGetsItsOwnHandler(): void
    {
        self::bootKernel();
        /** @var HandlerFactoryInterface $factory */
        $factory = static::getContainer()->get(HandlerFactoryInterface::class);

        $first = $factory->getHandler($this->createField(1));
        $second = $factory->getHandler($this->createField(3));

        self::assertInstanceOf(CustomFormFieldHandler::class, $first);
        self::assertNotSame($first, $second);
        // Without flushing, cleanPositions() returns the position after the last field of the handled custom form.
        self::assertSame(2.0, $first->cleanPositions(false));
        self::assertSame(4.0, $second->cleanPositions(false));
    }

    private function createField(int $fieldCount): CustomFormField
    {
        $customForm = new CustomForm();
        $field = null;
        for ($i = 0; $i < $fieldCount; ++$i) {
            $field = (new CustomFormField())->setCustomForm($customForm);
            $field->setPosition($i + 1);
        }
        \assert($field instanceof CustomFormField);

        return $field;
    }
}
