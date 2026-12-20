<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use RZ\Roadiz\CoreBundle\Form\Constraint\ValidHotspotJson;
use RZ\Roadiz\CoreBundle\Form\Constraint\ValidJson;
use RZ\Roadiz\CoreBundle\Form\Constraint\ValidYaml;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Country;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validation rules of a node-source field value, as denormalized by NodeSourceFieldDenormalizer.
 *
 * `required` is checked on every value, so on the final state of a node-source: at least one item for
 * documents, nodes, custom forms, many-to-many, multiple and collection fields, true for booleans, not blank
 * for the others; children-nodes fields are never checked. The other rules are only checked on changed values,
 * so that existing contents can still be saved: item counts (`minLength`/`maxLength`) of documents, nodes,
 * custom forms, many-to-many and multiple-provider fields, text lengths, node-types allowed in a nodes field
 * (its default values, on the nodes added to the previous value only), choices, e-mail, country, colour, JSON and
 * YAML syntax, document hotspots and crop alignments.
 *
 * Violation paths start with the field name.
 */
final readonly class NodeSourceFieldRules
{
    private const array COUNTED_TYPES = [
        FieldType::DOCUMENTS_T,
        FieldType::NODES_T,
        FieldType::CUSTOM_FORMS_T,
        FieldType::MANY_TO_MANY_T,
        FieldType::MULTI_PROVIDER_T,
    ];

    private const array TEXT_TYPES = [
        FieldType::STRING_T,
        FieldType::TEXT_T,
        FieldType::MARKDOWN_T,
        FieldType::RICHTEXT_T,
    ];

    public function __construct(private ValidatorInterface $validator)
    {
    }

    /**
     * @param array<mixed>|null $previous the value before the change: nodes already referenced are kept valid
     */
    public function validate(NodeTypeField $field, mixed $value, bool $changed, ?array $previous = null): ConstraintViolationListInterface
    {
        $context = $this->validator->startContext();
        $path = $field->getName();
        $constraints = $this->requiredConstraints($field);
        if ($changed) {
            $constraints = [...$constraints, ...$this->changeConstraints($field, $value)];
        }
        $context->atPath($path)->validate($value, $constraints);

        if ($changed && \is_array($value)) {
            $allowedNodeTypes = self::listDefaultValues($field);
            if (FieldType::NODES_T === $field->getType() && [] !== $allowedNodeTypes) {
                $added = array_filter($value, fn (Node $node) => !\in_array($node, $previous ?? [], true));
                $context->atPath($path)->validate(
                    array_values(array_map(fn (Node $node) => $node->getNodeTypeName(), $added)),
                    new Choice(choices: $allowedNodeTypes, multiple: true),
                );
            }
            if (FieldType::DOCUMENTS_T === $field->getType()) {
                foreach (array_values($value) as $index => $item) {
                    $itemPath = sprintf('%s[%d]', $path, $index);
                    $context->atPath($itemPath.'.hotspot')->validate($item['hotspot'] ?? null, new ValidHotspotJson());
                    $context->atPath($itemPath.'.imageCropAlignment')->validatePropertyValue(NodesSourcesDocuments::class, 'imageCropAlignment', $item['imageCropAlignment'] ?? null);
                }
            }
        }

        return $context->getViolations();
    }

    /**
     * Rules of a changed node-source base field (NodesSourcesInput::BASE_FIELDS): column lengths, and the SEO
     * rules of the back-office.
     */
    public function validateBase(string $name, mixed $value): ConstraintViolationListInterface
    {
        $context = $this->validator->startContext()->atPath($name);

        $context = match ($name) {
            'title' => $context->validatePropertyValue(NodesSources::class, 'title', $value),
            'metaTitle' => $context->validate($value, new Length(max: 80)),
            // NodesSourcesHead discards a meta-description of 20 characters or fewer: refuse it instead of
            // silently dropping it.
            'metaDescription' => $context->validate($value, new AtLeastOneOf(
                constraints: [new Blank(), new Length(min: 21)],
                message: 'A meta-description should either be left empty or be longer than 20 characters to stay relevant for SEO.',
                includeInternalMessages: false,
            )),
            default => $context,
        };

        return $context->getViolations();
    }

    /**
     * @return list<Constraint>
     */
    private function requiredConstraints(NodeTypeField $field): array
    {
        if (!$field->isRequired()) {
            return [];
        }

        return match ($field->getType()) {
            FieldType::CHILDREN_T => [],
            FieldType::DOCUMENTS_T, FieldType::NODES_T, FieldType::CUSTOM_FORMS_T, FieldType::MANY_TO_MANY_T,
            FieldType::MULTIPLE_T, FieldType::COLLECTION_T => [new NotNull(), new Count(min: 1)],
            FieldType::BOOLEAN_T => [new IsTrue()],
            default => [new NotBlank()],
        };
    }

    /**
     * @return list<Constraint>
     */
    private function changeConstraints(NodeTypeField $field, mixed $value): array
    {
        // An empty optional value is left to `required`.
        if ('' === $value) {
            return [];
        }
        $min = (int) $field->getMinLength() > 0 ? (int) $field->getMinLength() : null;
        $max = (int) $field->getMaxLength() > 0 ? (int) $field->getMaxLength() : null;
        $constraints = [];

        if ((null !== $min || null !== $max) && \in_array($field->getType(), self::COUNTED_TYPES, true)) {
            $constraints[] = new Count(min: $min, max: $max);
        }
        if ((null !== $min || null !== $max) && \in_array($field->getType(), self::TEXT_TYPES, true)) {
            $constraints[] = new Length(min: $min, max: $max);
        }

        $choices = self::listDefaultValues($field);

        return [...$constraints, ...match ($field->getType()) {
            FieldType::STRING_T => [new Length(max: 255)],
            FieldType::EMAIL_T => [new Email(), new Length(max: 255)],
            FieldType::COUNTRY_T => [new Country()],
            FieldType::COLOUR_T => [new HexadecimalColor()],
            FieldType::JSON_T => [new ValidJson()],
            FieldType::YAML_T => [new ValidYaml()],
            FieldType::ENUM_T => [] !== $choices ? [new Choice(choices: $choices)] : [],
            FieldType::MULTIPLE_T => [] !== $choices ? [new Choice(choices: $choices, multiple: true)] : [],
            default => [],
        }];
    }

    /**
     * Default values as a list of trimmed strings, read as the back-office forms do.
     *
     * @return list<string>
     */
    public static function listDefaultValues(NodeTypeField $field): array
    {
        return array_values(array_filter(
            array_map(fn (mixed $value) => trim(\is_scalar($value) ? (string) $value : ''), $field->getDefaultValuesAsArray()),
            fn (string $value) => '' !== $value,
        ));
    }
}
