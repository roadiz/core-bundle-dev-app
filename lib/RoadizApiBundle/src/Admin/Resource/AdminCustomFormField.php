<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A field of a custom form (`/api/admin/custom_form_fields/{id}`), with its translations and the provider field its
 * answers are sent to by the CRM webhook of the custom form (`crmMapping`).
 *
 * @internal
 */
final readonly class AdminCustomFormField implements AdminResourceInterface
{
    /**
     * @param list<array{locale: string, label: string|null, description: string|null, placeholder: string|null, choiceLabels: array<string, string>|null}> $translations
     */
    public function __construct(
        private CustomFormField $field,
        public int $id,
        /** Custom form id. */
        public int $customForm,
        /** Technical name, derived from the label on creation, then fixed: answers and the webhook mapping refer to it. */
        public string $name,
        public string $label,
        public ?string $description,
        public ?string $placeholder,
        /** Field type: 0 string, 1 date-time, 2 text, 4 markdown, 5 boolean, 6 integer, 7 decimal, 8 email, 9 documents, 15 single choice, 18 multiple choice, 22 date, 25 country. */
        public int $type,
        public bool $required,
        /** Choices as checkboxes or radio buttons rather than a select box. */
        public bool $expanded,
        /** Choices of single and multiple choice fields, separated by commas. */
        public ?string $defaultValues,
        /** Fields sharing a group name are gathered (tabs, fieldsets). */
        public ?string $groupName,
        /** HTML `autocomplete` value, null for none. */
        public ?string $autocomplete,
        /** Position among the fields of the custom form, from 1. */
        public float $position,
        /** Values in the other translations (those of the default translation are the field own values). */
        public array $translations,
        /** Provider field of the custom form CRM webhook mapped to this field, null when not mapped. */
        public ?string $crmMapping,
    ) {
    }

    public static function fromEntity(CustomFormField $field): self
    {
        $customForm = $field->getCustomForm();

        return new self(
            $field,
            $field->getId() ?? throw new \LogicException('Only persisted custom form fields are exposed.'),
            $customForm->getId() ?? throw new \LogicException('Only persisted custom forms are exposed.'),
            $field->getName(),
            $field->getLabel(),
            $field->getDescription(),
            $field->getPlaceholder(),
            $field->getType()->value,
            $field->isRequired(),
            $field->isExpanded(),
            $field->getDefaultValues(),
            $field->getGroupName(),
            $field->getAutocomplete(),
            $field->getPosition(),
            self::translationsOf($field),
            $customForm->getWebhookFieldMapping()[$field->getName()] ?? null,
        );
    }

    /**
     * @return list<array{locale: string, label: string|null, description: string|null, placeholder: string|null, choiceLabels: array<string, string>|null}>
     */
    public static function translationsOf(CustomFormField $field): array
    {
        $translations = [];
        foreach ($field->getTranslations() as $translation) {
            $translations[] = [$translation->getTranslation()->getId(), [
                'locale' => $translation->getTranslation()->getLocale(),
                'label' => $translation->getLabel(),
                'description' => $translation->getDescription(),
                'placeholder' => $translation->getPlaceholder(),
                'choiceLabels' => $translation->getChoiceLabels(),
            ]];
        }
        usort($translations, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_column($translations, 1);
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): CustomFormField
    {
        return $this->field;
    }
}
