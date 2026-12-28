<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentEmbedResult;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentUploadInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentUrlInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Document\DocumentEmbedder;
use RZ\Roadiz\CoreBundle\Document\DocumentUploader;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\Documents\Exceptions\APINeedsAuthentificationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates documents, 201 with the new or reused document:
 *
 * - `POST /api/admin/documents`: a multipart upload (DocumentUploader::upload);
 * - `POST /api/admin/documents/import`: a file downloaded from a URL (DocumentUploader::import), a dry run checks the
 *   URL without any network request;
 * - `POST /api/admin/documents/embed`: a media platform URL (DocumentEmbedder), with `documents` (a podcast feed may
 *   create several); a media the platform does not serve (or that cannot be downloaded) is a 422.
 *
 * An unreadable folder is a 404; the services vote ROLE_ACCESS_DOCUMENTS and FolderVoter::ATTACH. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminDocumentUploadInput|AdminDocumentUrlInput, AdminDocument|AdminDocumentEmbedResult|JsonResponse>
 *
 * @internal
 */
final readonly class DocumentCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DocumentUploader $uploader,
        private DocumentEmbedder $embedder,
        private FolderRepository $folderRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminDocumentNormalizer $normalizer,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminDocument|AdminDocumentEmbedResult|JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminDocumentUploadInput) {
            $file = $data->file ?? throw new \LogicException('Validated file.');
            $folder = $this->folder($actor, $data->folder);

            return AdminDryRun::run(
                $context,
                fn () => $this->uploader->check($actor, $file, $folder, $data->allowDuplicates),
                fn () => $this->normalizer->toResource($this->uploader->upload($actor, $file, $folder, $data->allowDuplicates)),
            );
        }
        if (!$data instanceof AdminDocumentUrlInput) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminDocumentUploadInput::class, AdminDocumentUrlInput::class));
        }
        $folder = $this->folder($actor, $data->folder);

        if (AdminDocumentEmbedResult::class !== ($operation->getOutput()['class'] ?? null)) {
            return AdminDryRun::run(
                $context,
                fn () => $this->uploader->checkImport($actor, $data->url, $folder),
                fn () => $this->normalizer->toResource($this->uploader->import($actor, $data->url, $folder, $data->allowDuplicates)),
            );
        }

        return AdminDryRun::run(
            $context,
            fn () => $this->embedder->check($actor, $data->url, $folder),
            function () use ($actor, $data, $folder): AdminDocumentEmbedResult {
                try {
                    $documents = $this->embedder->embed($actor, $data->url, $folder);
                } catch (HttpClientExceptionInterface|APINeedsAuthentificationException|\RuntimeException $exception) {
                    // Media finders signal a media not found with a plain RuntimeException; its subclasses (access
                    // denied, validation, storage…) are not the media's fault.
                    if (!$exception instanceof HttpClientExceptionInterface && !$exception instanceof APINeedsAuthentificationException && \RuntimeException::class !== $exception::class) {
                        throw $exception;
                    }
                    $message = 'The file could not be downloaded.';
                    throw new ValidationException(new ConstraintViolationList([new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $data, 'url', $data->url)]));
                }

                return new AdminDocumentEmbedResult(array_map(fn (Document $document) => $this->normalizer->toResource($document), $documents));
            },
        );
    }

    private function folder(Actor $actor, ?int $id): ?Folder
    {
        if (null === $id) {
            return null;
        }
        $folder = $this->folderRepository->find($id);
        if (null === $folder || !$this->authorizationChecker->isGranted($actor, FolderVoter::READ, $folder)) {
            throw new NotFoundHttpException('Folder not found.');
        }

        return $folder;
    }
}
