<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldInput;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * Body of `POST /api/admin/custom_forms/{id}/fields` (CustomFormManager::createField), validated by the service as the
 * back-office form.
 *
 * @internal
 */
final class AdminCustomFormFieldInput
{
    public function __construct(
        public string $label = '',
        public ?string $description = null,
        public ?string $placeholder = null,
        /** Field type value, see AdminCustomFormField::$type. */
        public FieldType $type = FieldType::STRING_T,
        public bool $required = false,
        public bool $expanded = false,
        /** Choices of single and multiple choice fields, separated by commas. */
        public ?string $defaultValues = null,
        public ?string $groupName = null,
        public ?string $autocomplete = null,
        /** Technical name, unused in the custom form; null derives it from the label. Fixed once created. */
        public ?string $name = null,
    ) {
    }

    public function toCoreInput(): CustomFormFieldInput
    {
        return new CustomFormFieldInput(
            $this->label,
            $this->description,
            $this->placeholder,
            $this->type,
            $this->required,
            $this->expanded,
            $this->defaultValues,
            $this->groupName,
            $this->autocomplete,
            $this->name,
        );
    }
}
