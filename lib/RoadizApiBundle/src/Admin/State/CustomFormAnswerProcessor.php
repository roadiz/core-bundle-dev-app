<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormAnswer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormAnswerExport;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

/**
 * Custom form answers through CustomFormManager, which votes, saves and logs identifiers only (see AdminDryRun):
 *
 * - `DELETE /api/admin/custom_form_answers/{id}`: deletes the answer, its values and attachments, 204;
 * - `POST /api/admin/custom_form_answers/{id}/process` and `…/unprocess`: marks it as processed or not, idempotent,
 *   200 with the answer;
 * - `GET /api/admin/custom_forms/{id}/answers/export`: every answer of the custom form as a CSV attachment, streamed
 *   row by row, latest first; cells a spreadsheet would read as formulas (`=`, `+`, `-`, `@`…) are prefixed with `'`.
 *
 * @implements ProcessorInterface<AdminCustomFormAnswer|AdminCustomFormAnswerExport, AdminCustomFormAnswer|Response|null>
 *
 * @internal
 */
final readonly class CustomFormAnswerProcessor implements ProcessorInterface
{
    public const string UNPROCESS = 'admin_custom_form_answer_unprocess';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CustomFormManager $customFormManager,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminCustomFormAnswer|Response|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminCustomFormAnswerExport) {
            return $this->export($actor, $data);
        }
        if (!$data instanceof AdminCustomFormAnswer) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminCustomFormAnswer::class, AdminCustomFormAnswerExport::class));
        }
        $answer = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkDeleteAnswer($actor, $answer),
                function () use ($actor, $answer): null {
                    $this->customFormManager->deleteAnswer($actor, $answer);

                    return null;
                },
            );
        }
        $processed = self::UNPROCESS !== $operation->getName();

        return AdminDryRun::run(
            $context,
            fn () => $this->customFormManager->checkProcessAnswer($actor, $answer, $processed),
            fn () => AdminCustomFormAnswer::fromEntity(
                $processed ? $this->customFormManager->processAnswer($actor, $answer) : $this->customFormManager->unprocessAnswer($actor, $answer),
                $this->documentNormalizer,
            ),
        );
    }

    private function export(Actor $actor, AdminCustomFormAnswerExport $export): StreamedResponse
    {
        $customForm = $export->getEntity();
        // Votes EXPORT_ANSWERS again and logs the export (custom form name and count only).
        [$headers, $rows] = $this->customFormManager->exportAnswers($actor, $customForm);
        $encoder = new CsvEncoder();
        $context = [CsvEncoder::HEADERS_KEY => $headers, CsvEncoder::NO_HEADERS_KEY => true, CsvEncoder::ESCAPE_FORMULAS_KEY => true];

        return new StreamedResponse(function () use ($encoder, $context, $headers, $rows): void {
            // Headers are labels typed in the back-office: escaped as any cell.
            echo $encoder->encode([array_combine($headers, $headers)], 'csv', $context);
            foreach ($rows as $row) {
                echo $encoder->encode([array_map(
                    fn (mixed $value) => $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : $value,
                    $row,
                )], 'csv', $context);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('%s_%s.csv', $customForm->getName(), date('YmdHi'))),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
