<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Form;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Form\EnumerationType;
use Symfony\Component\Form\Forms;

final class EnumerationTypeTest extends TestCase
{
    /**
     * Without an empty choice, browsers select the first value, which is then saved with the form.
     *
     * @dataProvider placeholders
     */
    public function testListStartsWithAnEmptyChoice(?string $fieldPlaceholder, bool $expanded, ?string $expected): void
    {
        $field = (new NodeTypeField())->setName('color')->setDefaultValues('[red, blue]');
        $field->setPlaceholder($fieldPlaceholder)->setExpanded($expanded);

        $view = Forms::createFormFactory()
            ->create(EnumerationType::class, null, ['nodeTypeField' => $field, 'required' => false])
            ->createView();

        self::assertSame($expected, $view->vars['placeholder']);
        self::assertSame(['red', 'blue'], array_values(array_column($view->vars['choices'], 'value')));
    }

    public static function placeholders(): iterable
    {
        yield 'none' => [null, false, 'choose.value'];
        yield 'empty' => ['', false, 'choose.value'];
        yield 'field placeholder' => ['Pick one', false, 'Pick one'];
        yield 'radio buttons' => [null, true, null];
        yield 'radio buttons with an empty choice' => ['', true, 'choose.value'];
    }
}
