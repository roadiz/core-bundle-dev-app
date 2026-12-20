<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceFieldRules;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * `required` is checked on every value (the final state); the other rules on changed values only.
 */
final class NodeSourceFieldRulesTest extends KernelTestCase
{
    public function testRequiredIsCheckedOnUnchangedValues(): void
    {
        $empty = [
            [FieldType::STRING_T, null],
            [FieldType::MARKDOWN_T, ''],
            [FieldType::BOOLEAN_T, false],
            [FieldType::DOCUMENTS_T, []],
            [FieldType::NODES_T, []],
            [FieldType::CUSTOM_FORMS_T, []],
            [FieldType::MANY_TO_MANY_T, []],
            [FieldType::MULTIPLE_T, null],
            [FieldType::COLLECTION_T, []],
            [FieldType::MANY_TO_ONE_T, null],
            [FieldType::MULTI_PROVIDER_T, []],
        ];
        foreach ($empty as [$type, $value]) {
            self::assertSame(['field'], $this->paths($this->field($type, required: true), $value, false), $type->name);
            self::assertSame([], $this->paths($this->field($type), $value, true), $type->name.' is optional');
        }
        self::assertSame([], $this->paths($this->field(FieldType::CHILDREN_T, required: true), null, false));
        self::assertSame([], $this->paths($this->field(FieldType::STRING_T, required: true), 'Title', false));
        self::assertSame([], $this->paths($this->field(FieldType::BOOLEAN_T, required: true), true, false));
    }

    public function testCountsAndLengthsOnlyOnChangedValues(): void
    {
        $item = ['document' => new Document(), 'hotspot' => null, 'imageCropAlignment' => null];
        $documents = $this->field(FieldType::DOCUMENTS_T, min: 2, max: 3);
        foreach ([[$item], [$item, $item, $item, $item]] as $value) {
            self::assertSame([], $this->paths($documents, $value, false));
            self::assertSame(['field'], $this->paths($documents, $value, true));
        }
        self::assertSame([], $this->paths($documents, [$item, $item], true));
        self::assertSame(['field'], $this->paths($this->field(FieldType::MULTI_PROVIDER_T, max: 1), [1, 2], true));

        $text = $this->field(FieldType::MARKDOWN_T, min: 2, max: 4);
        self::assertSame([], $this->paths($text, 'Too long', false));
        self::assertSame(['field'], $this->paths($text, 'Too long', true));
        self::assertSame(['field'], $this->paths($text, 'A', true));
        self::assertSame([], $this->paths($text, '', true), 'An empty optional text is left to required.');
        self::assertSame(['field'], $this->paths($this->field(FieldType::STRING_T), str_repeat('a', 256), true));
    }

    public function testNodesOfDisallowedTypesOnlyOnChangedValues(): void
    {
        $field = $this->field(FieldType::NODES_T, defaultValues: "- Page\n- ' Article '");
        $page = (new Node())->setNodeTypeName('Page');
        $article = (new Node())->setNodeTypeName('Article');
        $neutral = (new Node())->setNodeTypeName('Neutral');

        self::assertSame([], $this->paths($field, [$page, $neutral], false));
        self::assertSame(['field'], $this->paths($field, [$page, $neutral], true));
        self::assertSame([], $this->paths($field, [$page, $article], true));
        self::assertSame([], $this->paths($this->field(FieldType::NODES_T), [$neutral], true), 'Any node-type without default values.');
        self::assertSame([], $this->paths($field, [$article, $neutral], true, [$neutral]), 'Nodes already referenced are kept.');
        self::assertSame(['field'], $this->paths($field, [$neutral, $page, (new Node())->setNodeTypeName('Neutral')], true, [$neutral]), 'Only added nodes are checked.');
    }

    public function testFormatsOnlyOnChangedValues(): void
    {
        $invalid = [
            [$this->field(FieldType::ENUM_T, defaultValues: "- dark\n- light"), 'blue', 'dark'],
            [$this->field(FieldType::MULTIPLE_T, defaultValues: "- dark\n- light"), ['dark', 'blue'], ['light', 'dark']],
            [$this->field(FieldType::EMAIL_T), 'not an e-mail', 'editor@example.com'],
            [$this->field(FieldType::COUNTRY_T), 'XX', 'FR'],
            [$this->field(FieldType::COLOUR_T), 'red', '#FF00aa'],
            [$this->field(FieldType::JSON_T), '{"a":', '{"a": 1}'],
            [$this->field(FieldType::YAML_T), "a: [b\n", "a: [b]\n"],
        ];
        foreach ($invalid as [$field, $wrong, $right]) {
            self::assertSame([], $this->paths($field, $wrong, false), $field->getType()->name);
            self::assertSame(['field'], $this->paths($field, $wrong, true), $field->getType()->name);
            self::assertSame([], $this->paths($field, $right, true), $field->getType()->name);
            self::assertSame([], $this->paths($field, '', true), $field->getType()->name.' empty');
        }
    }

    public function testDocumentHotspotsAndCropAlignmentsOnChangedValues(): void
    {
        $field = $this->field(FieldType::DOCUMENTS_T);
        $value = [
            ['document' => new Document(), 'hotspot' => ['x' => 0.5, 'y' => 0.5], 'imageCropAlignment' => 'top-left'],
            ['document' => new Document(), 'hotspot' => ['x' => 2, 'y' => 0.5], 'imageCropAlignment' => 'middle'],
        ];

        self::assertSame([], $this->paths($field, $value, false));
        self::assertSame(['field[1].hotspot', 'field[1].imageCropAlignment'], $this->paths($field, $value, true));
    }

    /**
     * @param array<mixed>|null $previous
     *
     * @return list<string>
     */
    private function paths(NodeTypeField $field, mixed $value, bool $changed, ?array $previous = null): array
    {
        $rules = new NodeSourceFieldRules(self::getContainer()->get(ValidatorInterface::class));

        return array_values(array_unique(array_map(
            fn (ConstraintViolationInterface $violation) => $violation->getPropertyPath(),
            iterator_to_array($rules->validate($field, $value, $changed, $previous)),
        )));
    }

    private function field(FieldType $type, bool $required = false, ?int $min = null, ?int $max = null, ?string $defaultValues = null): NodeTypeField
    {
        $field = (new NodeTypeField())
            ->setName('field')
            ->setType($type)
            ->setRequired($required)
            ->setMinLength($min)
            ->setMaxLength($max);
        $field->setDefaultValues($defaultValues);

        return $field;
    }
}
