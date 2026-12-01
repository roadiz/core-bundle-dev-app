<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Entity;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

final class NodeTypeFieldTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldType, bool, bool, bool}> type, universal, excludeFromTranslation, translatable
     */
    public static function translatableProvider(): iterable
    {
        foreach (FieldType::cases() as $type) {
            $translatableType = \in_array($type, FieldType::translatableTypes(), true);
            yield $type->name => [$type, false, false, $translatableType];
            yield $type->name.' universal' => [$type, true, false, false];
            yield $type->name.' excluded from translation' => [$type, false, true, $translatableType];
        }
    }

    /**
     * @dataProvider translatableProvider
     */
    public function testIsTranslatable(FieldType $type, bool $universal, bool $excludeFromTranslation, bool $translatable): void
    {
        $field = (new NodeTypeField())
            ->setType($type)
            ->setUniversal($universal)
            ->setExcludeFromTranslation($excludeFromTranslation);

        self::assertSame($translatable, $field->isTranslatable());
    }
}
