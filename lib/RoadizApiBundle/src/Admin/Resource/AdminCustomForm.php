<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A custom form (`/api/admin/custom_forms`), with its translations, its CRM webhook and its fields. The webhook
 * configuration may hold provider credentials: only its keys are exposed, never its values.
 *
 * @internal
 */
final readonly class AdminCustomForm implements AdminResourceInterface
{
    /**
     * @param list<array{locale: string, displayName: string|null, description: string|null, email: string|null, groupLabels: array<string, string>|null, successMessage: string|null, confirmationEmailSubject: string|null}> $translations
     * @param array{enabled: bool, provider: string|null, fieldMapping: array<string, string|null>, configuredKeys: list<string>}                                                                                              $webhook
     * @param list<array{id: int|null, name: string, label: string, type: int, groupName: string|null, required: bool}>|null                                                                                                   $fields
     */
    public function __construct(
        private CustomForm $customForm,
        public int $id,
        /** Technical name (slug), derived from the display name on creation, then fixed. */
        public string $name,
        public string $displayName,
        public ?string $description,
        /** Notification emails, separated by commas. */
        public ?string $email,
        public ?string $successMessage,
        public ?string $confirmationEmailSubject,
        /** How long answers are kept (ISO 8601 duration: P7D, P14D, P1M, P3M, P6M, P1Y, P2Y), null for ever. */
        public ?string $retentionTime,
        public bool $open,
        public ?\DateTimeInterface $closeDate,
        /** Hexadecimal color (`#rrggbb`), null for none. */
        public ?string $color,
        /** Values in the other translations (those of the default translation are the custom form own values). */
        public array $translations,
        /** CRM webhook: `configuredKeys` lists the configuration keys holding a value, never the values. */
        public array $webhook,
        /** Fields by position, as summaries (each one is `/api/admin/custom_form_fields/{id}`); only read on the item (null in collections). */
        public ?array $fields,
        /** Number of answers, not part of the ETag. */
        public int $answerCount,
        public ?\DateTimeInterface $createdAt,
        public ?\DateTimeInterface $updatedAt,
    ) {
    }

    /**
     * @param bool $withFields reads the fields (item only: one query per custom form)
     */
    public static function fromEntity(CustomForm $customForm, int $answerCount, bool $withFields = true): self
    {
        return new self(
            $customForm,
            $customForm->getId() ?? throw new \LogicException('Only persisted custom forms are exposed.'),
            $customForm->getName(),
            $customForm->getDisplayName(),
            $customForm->getDescription(),
            $customForm->getEmail(),
            $customForm->getSuccessMessage(),
            $customForm->getConfirmationEmailSubject(),
            $customForm->getRetentionTime(),
            $customForm->isOpen(),
            $customForm->getCloseDate(),
            $customForm->getColor(),
            self::translationsOf($customForm),
            [
                'enabled' => $customForm->isWebhookEnabled(),
                'provider' => $customForm->getWebhookProvider(),
                'fieldMapping' => $customForm->getWebhookFieldMapping() ?? [],
                'configuredKeys' => array_values(array_map(strval(...), array_keys(array_filter(
                    $customForm->getWebhookExtraConfig() ?? [],
                    fn (mixed $value) => !\in_array($value, [null, ''], true),
                )))),
            ],
            $withFields ? array_values($customForm->getFields()->map(fn (CustomFormField $field) => [
                'id' => $field->getId(),
                'name' => $field->getName(),
                'label' => $field->getLabel(),
                'type' => $field->getType()->value,
                'groupName' => $field->getGroupName(),
                'required' => $field->isRequired(),
            ])->toArray()) : null,
            $answerCount,
            $customForm->getCreatedAt(),
            $customForm->getUpdatedAt(),
        );
    }

    /**
     * @return list<array{locale: string, displayName: string|null, description: string|null, email: string|null, groupLabels: array<string, string>|null, successMessage: string|null, confirmationEmailSubject: string|null}>
     */
    public static function translationsOf(CustomForm $customForm): array
    {
        $translations = [];
        foreach ($customForm->getTranslations() as $translation) {
            $translations[] = [$translation->getTranslation()->getId(), [
                'locale' => $translation->getTranslation()->getLocale(),
                'displayName' => $translation->getDisplayName(),
                'description' => $translation->getDescription(),
                'email' => $translation->getEmail(),
                'groupLabels' => $translation->getGroupLabels(),
                'successMessage' => $translation->getSuccessMessage(),
                'confirmationEmailSubject' => $translation->getConfirmationEmailSubject(),
            ]];
        }
        usort($translations, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_column($translations, 1);
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): CustomForm
    {
        return $this->customForm;
    }
}
