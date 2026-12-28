<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Document\DocumentFileReplacer;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `POST /api/admin/documents/{id}/file` (`multipart/form-data`): replaces the file of the document with the uploaded
 * `file`; `keepPrevious` (`1`/`true`) keeps the previous file as a new "original_" document. DocumentFileReplacer
 * votes, validates the upload (failed upload, file type never stored: 422 on `file`), detects the MIME type from the
 * content, saves and logs; 200 with the document. A request without file is a 422 on `file`. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminDocument, AdminDocument|JsonResponse>
 *
 * @internal
 */
final readonly class DocumentFileProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DocumentFileReplacer $documentFileReplacer,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminDocument|JsonResponse
    {
        $request = $context['request'] ?? null;
        if (!$data instanceof AdminDocument || !$request instanceof Request) {
            throw new \LogicException(\sprintf('Expected %s and a request.', AdminDocument::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $document = $data->getEntity();
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('No file was uploaded.', null, [], $request, 'file', null)]));
        }
        $keepPrevious = $request->request->getBoolean('keepPrevious');

        return AdminDryRun::run(
            $context,
            fn () => $this->documentFileReplacer->check($actor, $document, $file, $keepPrevious),
            fn () => $this->normalizer->toResource($this->documentFileReplacer->replace($actor, $document, $file, $keepPrevious)),
        );
    }
}
