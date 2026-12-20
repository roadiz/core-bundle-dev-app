<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class CustomFormAnswerSerializer
{
    /**
     * Answer columns that are not fields. They keep their name: a field with the same label gets another column.
     */
    public const array RESERVED_COLUMNS = ['ip', 'submitted.date', 'locale'];

    public function __construct(private UrlGeneratorInterface $urlGenerator)
    {
    }

    /**
     * The column of each field, keyed by field identifier: its label, unless an answer column or a previous field
     * already uses it. A " (field)" suffix is then added, again until the column is used by no answer column nor
     * label, so that no value is overwritten.
     *
     * @return array<int, string>
     */
    public static function fieldColumns(CustomForm $customForm): array
    {
        $used = array_flip([...self::RESERVED_COLUMNS, ...$customForm->getFieldsLabels()]);
        $claimed = array_flip(self::RESERVED_COLUMNS);
        $columns = [];
        foreach ($customForm->getFields() as $field) {
            $column = $label = $field->getLabel();
            if (isset($claimed[$label])) {
                do {
                    $column .= ' (field)';
                } while (isset($used[$column]));
                $used[$column] = true;
            }
            $claimed[$label] = true;
            $columns[(int) $field->getId()] = $column;
        }

        return $columns;
    }

    /**
     * @return array<string, mixed> answer columns, then field columns (see fieldColumns())
     *
     * @throws \Exception
     */
    public function toSimpleArray(CustomFormAnswer $answer): array
    {
        $answers = [
            'ip' => $answer->getIp(),
            'submitted.date' => $answer->getSubmittedAt(),
        ];
        $columns = self::fieldColumns($answer->getCustomForm());
        /** @var CustomFormFieldAttribute $answerAttr */
        foreach ($answer->getAnswerFields() as $answerAttr) {
            $field = $answerAttr->getCustomFormField();
            if ($field->isDocuments()) {
                $answers[$columns[(int) $field->getId()] ?? $field->getLabel()] = implode(PHP_EOL, $answerAttr->getDocuments()->map(fn (Document $document) => $this->documentReference($document))->toArray());
            } else {
                $answers[$columns[(int) $field->getId()] ?? $field->getLabel()] = $answerAttr->getValue();
            }
        }

        return $answers;
    }

    /**
     * The back-office download URL of an attachment, or its identifier when the back-office routes are not
     * installed (e.g. the admin API without Rozier).
     */
    private function documentReference(Document $document): string
    {
        try {
            return $this->urlGenerator->generate('documentsDownloadPage', [
                'documentId' => $document->getId(),
            ], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RouteNotFoundException) {
            return (string) $document->getId();
        }
    }
}
