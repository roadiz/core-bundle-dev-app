<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * A field of a node-type schema (AdminNodeType). Not a resource on its own.
 *
 * @internal
 */
final readonly class AdminNodeTypeField
{
    /**
     * @param list<string>|null $allowedNodeTypes
     * @param list<string>|null $proposedNodeTypes
     * @param list<string>|null $choices
     */
    public function __construct(
        /** Field name, the node-source property name. */
        public string $name,
        public string $label,
        public ?string $description,
        /** Field type, as in node-type YAML files, e.g. `string`, `markdown`, `documents`, `nodes`. */
        public string $type,
        public ?string $groupName,
        /** Whether a value is required: at least one item for a relation field. */
        public bool $required,
        /** Whether the value is shared by all translations (edited in the default translation). */
        public bool $universal,
        /** Whether the value differs per translation (not universal and of a text type). */
        public bool $translatable,
        /** Whether automatic translation skips this field. It may still be translated by hand. */
        public bool $excludeFromTranslation,
        /** Whether the field is shown in the back-office form; hidden fields are not written. */
        public bool $visible,
        /** Minimum number of items of a relation field, or minimum length of a text field. */
        public ?int $minLength,
        /** Maximum number of items of a relation field, or maximum length of a text field. */
        public ?int $maxLength,
        /** `nodes` field: node-types a referenced node must have (any type when empty). */
        public ?array $allowedNodeTypes,
        /** `children-nodes` field: node-types proposed for children, as a hint (not enforced). */
        public ?array $proposedNodeTypes,
        /** Choice field: allowed values. */
        public ?array $choices,
    ) {
    }

    public static function fromField(NodeTypeField $field): self
    {
        $type = $field->getType();
        $listValues = match ($type) {
            FieldType::NODES_T, FieldType::CHILDREN_T, FieldType::ENUM_T, FieldType::MULTIPLE_T,
            FieldType::RADIO_GROUP_T, FieldType::CHECK_GROUP_T => self::listDefaultValues($field),
            default => null,
        };

        return new self(
            $field->getName(),
            $field->getLabel(),
            $field->getDescription(),
            preg_replace('#\.type$#', '', FieldType::humanValues()[$type->value] ?? strtolower($type->name)) ?? '',
            $field->getGroupName(),
            $field->isRequired(),
            $field->isUniversal(),
            $field->isTranslatable(),
            $field->isExcludedFromTranslation(),
            $field->isVisible(),
            $field->getMinLength(),
            $field->getMaxLength(),
            FieldType::NODES_T === $type ? $listValues : null,
            FieldType::CHILDREN_T === $type ? $listValues : null,
            \in_array($type, [FieldType::NODES_T, FieldType::CHILDREN_T], true) ? null : $listValues,
        );
    }

    /**
     * Default values as a list of strings, read as the back-office forms do
     * (`getDefaultValuesAsArray()`).
     *
     * @return list<string>
     */
    private static function listDefaultValues(NodeTypeField $field): array
    {
        return array_values(array_filter(
            array_map(fn (mixed $value) => trim(\is_scalar($value) ? (string) $value : ''), $field->getDefaultValuesAsArray()),
            fn (string $value) => '' !== $value,
        ));
    }
}
