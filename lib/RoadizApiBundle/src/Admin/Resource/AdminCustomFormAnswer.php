<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An answer to a custom form (`/api/admin/custom_form_answers/{id}`): personal data, only served with
 * CustomFormAnswerVoter::READ. Attachments are document references (id, label, accessible), never file paths nor URLs.
 *
 * @internal
 */
final readonly class AdminCustomFormAnswer implements AdminResourceInterface
{
    /**
     * @param list<array{field: int|null, name: string, label: string, type: int, groupName: string|null, value: string|null, documents: list<array{id: int|null, label: string|null, accessible: bool}>|null}>|null $values
     */
    public function __construct(
        private CustomFormAnswer $answer,
        public int $id,
        /** IRI of the custom form. */
        public string $customForm,
        /** Locale the answer was submitted in, null when the custom form was not translated. */
        public ?string $locale,
        public string $ip,
        /** Value of the first email field, when it is a valid email. */
        public ?string $email,
        public ?\DateTimeInterface $submittedAt,
        /** When the answer was marked as processed, null while it is not. */
        public ?\DateTimeInterface $processedAt,
        /** User identifier of who processed it (`system` for the console), null when unknown or deleted. */
        public ?string $processedBy,
        /**
         * Field values, in the field order: `value` is null for a documents field, whose attachments are `documents`
         * (opaque when not readable). Only read on the item (null in collections).
         */
        public ?array $values,
    ) {
    }

    /**
     * @param AdminDocumentNormalizer|null $documents reads the values (item only: they cost queries)
     */
    public static function fromEntity(CustomFormAnswer $answer, ?AdminDocumentNormalizer $documents = null): self
    {
        $values = null;
        if (null !== $documents) {
            $attributes = $answer->getAnswerFields()->toArray();
            usort($attributes, fn (CustomFormFieldAttribute $a, CustomFormFieldAttribute $b) => $a->getCustomFormField()->getPosition() <=> $b->getCustomFormField()->getPosition());
            $values = array_map(function (CustomFormFieldAttribute $attribute) use ($documents): array {
                $field = $attribute->getCustomFormField();
                $isDocuments = $field->isDocuments();

                return [
                    'field' => $field->getId(),
                    'name' => $field->getName(),
                    'label' => $field->getLabel(),
                    'type' => $field->getType()->value,
                    'groupName' => $field->getGroupName(),
                    // As the back-office shows it (dates reformatted); never the document paths getValue() lists.
                    'value' => $isDocuments ? null : $attribute->getValue(),
                    'documents' => $isDocuments ? array_values(array_map(
                        fn (Document $document) => $documents->reference($document),
                        $attribute->getDocuments()->toArray(),
                    )) : null,
                ];
            }, $attributes);
        }

        return new self(
            $answer,
            $answer->getId() ?? throw new \LogicException('Only persisted answers are exposed.'),
            '/api/admin/custom_forms/'.$answer->getCustomForm()->getId(),
            $answer->getLocale(),
            $answer->getIp(),
            $answer->getEmail(),
            $answer->getSubmittedAt(),
            $answer->getProcessedAt(),
            $answer->getProcessedBy(),
            $values,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): CustomFormAnswer
    {
        return $this->answer;
    }
}
