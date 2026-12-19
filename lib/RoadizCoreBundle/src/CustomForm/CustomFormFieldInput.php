<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * Values of a custom form field, as CustomFormManager::createField() and updateField() set them. A null name is
 * derived from the label on creation (made unique within the custom form) and left unchanged on edition, where an
 * explicit name must be the stored one: the name is frozen once saved.
 */
final class CustomFormFieldInput
{
    public function __construct(
        public string $label = '',
        public ?string $description = null,
        public ?string $placeholder = null,
        public FieldType $type = FieldType::STRING_T,
        public bool $required = false,
        public bool $expanded = false,
        public ?string $defaultValues = null,
        public ?string $groupName = null,
        public ?string $autocomplete = null,
        public ?string $name = null,
    ) {
    }

    public static function fromField(CustomFormField $field): self
    {
        return new self(
            $field->getLabel(),
            $field->getDescription(),
            $field->getPlaceholder(),
            $field->getType(),
            $field->isRequired(),
            $field->isExpanded(),
            $field->getDefaultValues(),
            $field->getGroupName(),
            $field->getAutocomplete(),
        );
    }
}
