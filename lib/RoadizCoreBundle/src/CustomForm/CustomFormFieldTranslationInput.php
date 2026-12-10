<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldTranslation;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Values of a custom form field in a non-default translation, as CustomFormManager::updateFieldTranslation() sets
 * them. Values are trimmed, an empty value falls back to the default translation one, and an input without any value
 * deletes the translation.
 */
final class CustomFormFieldTranslationInput
{
    /**
     * @param array<string, string|null> $choiceLabels labels keyed by the default translation choice
     */
    public function __construct(
        #[Assert\Length(max: 250)]
        public ?string $label = null,
        public ?string $description = null,
        #[Assert\Length(max: 250)]
        public ?string $placeholder = null,
        public array $choiceLabels = [],
    ) {
    }

    /**
     * Labels of choices the field no longer has are left out, so saving the input removes them.
     */
    public static function fromTranslation(?CustomFormFieldTranslation $translation): self
    {
        $choices = $translation?->getCustomFormField()->getDefaultValuesAsArray() ?? [];

        return new self(
            $translation?->getLabel(),
            $translation?->getDescription(),
            $translation?->getPlaceholder(),
            array_intersect_key($translation?->getChoiceLabels() ?? [], array_flip($choices)),
        );
    }

    /**
     * Trimmed copy, without empty values.
     *
     * @internal
     */
    public function normalized(): self
    {
        return new self(self::clean($this->label), self::clean($this->description), self::clean($this->placeholder), self::cleanMap($this->choiceLabels));
    }

    public function isEmpty(): bool
    {
        $input = $this->normalized();

        return null === $input->label && null === $input->description && null === $input->placeholder && [] === $input->choiceLabels;
    }

    /**
     * @internal
     */
    public static function clean(?string $value): ?string
    {
        $value = null !== $value ? trim($value) : null;

        return '' === $value ? null : $value;
    }

    /**
     * @param array<array-key, string|null> $labels
     *
     * @return array<string, string>
     *
     * @internal
     */
    public static function cleanMap(array $labels): array
    {
        $cleaned = [];
        foreach ($labels as $key => $label) {
            if (null !== $label = self::clean($label)) {
                $cleaned[(string) $key] = $label;
            }
        }

        return $cleaned;
    }
}
