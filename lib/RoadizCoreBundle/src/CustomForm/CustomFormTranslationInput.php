<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Values of a custom form in a non-default translation, as CustomFormManager::updateTranslation() sets them. Values are
 * trimmed, an empty value falls back to the default translation one, and an input without any value deletes the
 * translation.
 */
final class CustomFormTranslationInput
{
    /**
     * @param array<string, string|null> $groupLabels labels keyed by the default translation group name
     */
    public function __construct(
        #[Assert\Length(max: 250)]
        public ?string $displayName = null,
        public ?string $description = null,
        public ?string $email = null,
        public array $groupLabels = [],
        public ?string $successMessage = null,
        #[Assert\Length(max: 250)]
        public ?string $confirmationEmailSubject = null,
    ) {
    }

    /**
     * Labels of groups the custom form no longer has are left out, so saving the input removes them.
     */
    public static function fromTranslation(?CustomFormTranslation $translation): self
    {
        $groups = [];
        foreach ($translation?->getCustomForm()->getFields() ?? [] as $field) {
            $groups[(string) $field->getGroupName()] = true;
        }

        return new self(
            $translation?->getDisplayName(),
            $translation?->getDescription(),
            $translation?->getEmail(),
            array_intersect_key($translation?->getGroupLabels() ?? [], $groups),
            $translation?->getSuccessMessage(),
            $translation?->getConfirmationEmailSubject(),
        );
    }

    /**
     * Trimmed copy, without empty values.
     *
     * @internal
     */
    public function normalized(): self
    {
        return new self(
            CustomFormFieldTranslationInput::clean($this->displayName),
            CustomFormFieldTranslationInput::clean($this->description),
            CustomFormFieldTranslationInput::clean($this->email),
            CustomFormFieldTranslationInput::cleanMap($this->groupLabels),
            CustomFormFieldTranslationInput::clean($this->successMessage),
            CustomFormFieldTranslationInput::clean($this->confirmationEmailSubject),
        );
    }

    public function isEmpty(): bool
    {
        $input = $this->normalized();

        return null === $input->displayName && null === $input->description && null === $input->email && [] === $input->groupLabels
            && null === $input->successMessage && null === $input->confirmationEmailSubject;
    }

    #[Assert\Callback]
    public function validateEmails(ExecutionContextInterface $context): void
    {
        CustomFormInput::validateEmailList($this->email, $context);
    }
}
