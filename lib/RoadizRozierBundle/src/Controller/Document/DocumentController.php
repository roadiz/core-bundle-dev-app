<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Document\DocumentDeleter;
use RZ\Roadiz\CoreBundle\Document\DocumentUploader;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\EntityHandler\DocumentHandler;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\RozierBundle\Controller\Ajax\AbstractAjaxController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\String\UnicodeString;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class DocumentController extends AbstractController
{
    public function __construct(
        private readonly ExplorerItemFactoryInterface $explorerItemFactory,
        private readonly HandlerFactoryInterface $handlerFactory,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    public function deleteAction(Request $request, DocumentDeleter $documentDeleter, Actor $actor, int $documentId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS_DELETE');

        /** @var Document|null $document */
        $document = $this->managerRegistry->getRepository(Document::class)->find($documentId);

        if (null === $document) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(DocumentVoter::DELETE, $document);

        $form = $this->buildDeleteForm($document);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $form->getData()['documentId'] == $document->getId()
        ) {
            $name = (string) $document;
            try {
                $documentDeleter->delete($actor, $document);
                $this->addFlash('confirm', $this->translator->trans('document.%name%.deleted', ['%name%' => $name]));
            } catch (AccessDeniedException $e) {
                throw $e;
            } catch (\Exception $e) {
                $this->logger->error($e->getMessage());
                $this->addFlash('error', $this->translator->trans('document.%name%.cannot_delete', ['%name%' => $name]));
            }

            return $this->redirectToRoute('documentsHomePage');
        }

        return $this->render('@RoadizRozier/documents/delete.html.twig', [
            'document' => $document,
            'warnings' => $documentDeleter->check($actor, $document)->warnings,
            'form' => $form->createView(),
        ]);
    }

    public function bulkDeleteAction(
        Request $request,
        DocumentDeleter $documentDeleter,
        DocumentRepository $documentRepository,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS_DELETE');

        $documentsIds = $request->get('documents', []);

        if (is_string($documentsIds)) {
            $documentsIds = json_decode($documentsIds, true, flags: JSON_THROW_ON_ERROR);
        }

        if (!is_array($documentsIds) || count($documentsIds) <= 0) {
            throw $this->createNotFoundException('No selected documents to delete.');
        }

        // Raw documents are deleted with their document only.
        $documents = array_values(array_filter(
            $documentRepository->findByIdsIncludingRaw(array_map(intval(...), array_filter($documentsIds, is_numeric(...)))),
            fn (Document $document) => !$document->isRaw(),
        ));

        if (0 === count($documents)) {
            throw $this->createNotFoundException();
        }
        foreach ($documents as $document) {
            $this->denyAccessUnlessGranted(DocumentVoter::DELETE, $document);
        }

        $form = $this->buildBulkDeleteForm($documentsIds);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $names = array_map(fn (Document $document) => (string) $document, $documents);
            $documentDeleter->deleteMany($actor, $documents);
            foreach ($names as $name) {
                $this->addFlash('confirm', $this->translator->trans('document.%name%.deleted', ['%name%' => $name]));
            }

            return $this->redirectToRoute('documentsHomePage');
        }

        return $this->render('@RoadizRozier/documents/bulkDelete.html.twig', [
            'documents' => $documents,
            'warnings' => $documentDeleter->checkMany($actor, $documents)->warnings,
            'form' => $form->createView(),
            'action' => '?'.http_build_query(['documents' => $documentsIds]),
        ]);
    }

    /**
     * Download document file.
     *
     * @throws FilesystemException
     */
    public function downloadAction(Request $request, int $documentId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var Document|null $document */
        $document = $this->managerRegistry
            ->getRepository(Document::class)
            ->find($documentId);

        if (null !== $document) {
            $this->denyAccessUnlessGranted(DocumentVoter::DOWNLOAD, $document);
            /** @var DocumentHandler $handler */
            $handler = $this->handlerFactory->getHandler($document);

            try {
                return $handler->getDownloadResponse();
            } catch (ResourceNotFoundException $exception) {
                throw $this->createNotFoundException('Document file does not exist.', $exception);
            }
        }

        throw $this->createNotFoundException();
    }

    /**
     * Download document file inline.
     *
     * @throws FilesystemException
     */
    public function downloadInlineAction(Request $request, int $documentId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var Document|null $document */
        $document = $this->managerRegistry
            ->getRepository(Document::class)
            ->find($documentId);

        if (null !== $document) {
            $this->denyAccessUnlessGranted(DocumentVoter::DOWNLOAD, $document);
            /** @var DocumentHandler $handler */
            $handler = $this->handlerFactory->getHandler($document);

            try {
                return $handler->getDownloadResponse(false);
            } catch (ResourceNotFoundException $exception) {
                throw $this->createNotFoundException('Document file does not exist.', $exception);
            }
        }

        throw $this->createNotFoundException();
    }

    public function uploadAction(
        Request $request,
        DocumentUploader $documentUploader,
        Actor $actor,
        ?int $folderId = null,
        string $_format = 'html',
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $folder = null;
        if (null !== $folderId && $folderId > 0) {
            $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);
        }
        if (null !== $folder) {
            $this->denyAccessUnlessGranted(FolderVoter::ATTACH, $folder);
        }

        $isXhr = 'json' === $_format || $request->isXmlHttpRequest();

        /*
         * The Dropzone-based uploader (RzFileUpload.ts) cannot submit the form's own
         * CSRF field, it sends the ajax CSRF token as a `_token` form field instead
         * (same token/intention already used by other ajax endpoints, see
         * AbstractAjaxController::AJAX_TOKEN_INTENTION) — not as a header: nginx's
         * default `underscores_in_headers off` silently drops any header containing
         * an underscore, which would break this in most deployments. Validate it
         * manually for XHR uploads and keep the form's own auto-rendered CSRF field
         * for the plain <noscript> form fallback.
         */
        $submittedToken = $request->request->get('_token');
        if (
            $request->isMethod('POST')
            && $isXhr
            && !$this->isCsrfTokenValid(
                AbstractAjaxController::AJAX_TOKEN_INTENTION,
                \is_string($submittedToken) ? $submittedToken : null
            )
        ) {
            return new JsonResponse([
                'errors' => ['attachment' => [$this->translator->trans('document.upload.invalid_csrf_token')]],
            ], Response::HTTP_BAD_REQUEST);
        }

        $form = $this->buildUploadForm($folderId, !$isXhr);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                $file = $form->get('attachment')->getData();
                $check = $file instanceof UploadedFile ? $documentUploader->check($actor, $file, $folder) : null;
                if (null === $check || !$check->isValid()) {
                    $msg = null === $check ? $this->translator->trans('document.cannot_persist') : $this->violationMessage($check);
                    $this->addFlash('error', $msg);
                    if ($isXhr) {
                        return new JsonResponse([
                            'errors' => ['attachment' => [$msg]],
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
                }

                $document = $documentUploader->upload($actor, $file, $folder);
                $this->addFlash('confirm', $this->translator->trans('document.%name%.uploaded', [
                    '%name%' => (new UnicodeString((string) $document))->truncate(50, '...')->toString(),
                ]));

                if ($isXhr) {
                    return new JsonResponse([
                        'success' => true,
                        'document' => $this->explorerItemFactory->createForEntity($document)->toArray(),
                    ], Response::HTTP_CREATED);
                }

                return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
            } elseif ($isXhr) {
                /*
                 * Bad form submitted
                 */
                $errorPerForm = [];
                /** @var Form $child */
                foreach ($form as $child) {
                    if ($child->isSubmitted() && !$child->isValid()) {
                        /** @var FormError $error */
                        foreach ($child->getErrors() as $error) {
                            $errorPerForm[$child->getName()][] = $this->translator->trans($error->getMessage());
                        }
                    }
                }

                return new JsonResponse(
                    [
                        'errors' => $errorPerForm,
                    ],
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        return $this->render('@RoadizRozier/documents/upload.html.twig', [
            'form' => $form->createView(),
            'maxUploadSize' => UploadedFile::getMaxFilesize() / 1024 / 1024,
            'folder' => $folder,
        ]);
    }

    private function buildDeleteForm(Document $doc): FormInterface
    {
        $defaults = [
            'documentId' => $doc->getId(),
        ];
        $builder = $this->createFormBuilder($defaults)
            ->add('documentId', HiddenType::class, [
                'data' => $doc->getId(),
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ]);

        return $builder->getForm();
    }

    private function buildBulkDeleteForm(array $documentsIds): FormInterface
    {
        $defaults = [
            'checksum' => md5(serialize($documentsIds)),
        ];
        $builder = $this->createFormBuilder($defaults, [
            'action' => '?'.http_build_query(['documents' => $documentsIds]),
        ])
            ->add('checksum', HiddenType::class, [
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ]);

        return $builder->getForm();
    }

    /**
     * @param bool $csrfProtection Disabled for XHR uploads: the token is validated
     *                             manually from the ajax header in uploadAction() instead,
     *                             since the Dropzone uploader never submits the form's own
     *                             CSRF field
     */
    private function buildUploadForm(?int $folderId = null, bool $csrfProtection = true): FormInterface
    {
        $builder = $this->createFormBuilder([], [
            'csrf_protection' => $csrfProtection,
        ])
            ->add('attachment', FileType::class, [
                'label' => 'choose.documents.to_upload',
                'constraints' => [
                    new File(),
                ],
            ]);

        if (
            null !== $folderId
            && $folderId > 0
        ) {
            $builder->add('folderId', HiddenType::class, [
                'data' => $folderId,
            ]);
        }

        return $builder->getForm();
    }

    private function violationMessage(CheckResult $check): string
    {
        $violation = $check->violations->get(0);

        return '' !== $violation->getMessageTemplate()
            ? $this->translator->trans($violation->getMessageTemplate(), $violation->getParameters())
            : (string) $violation->getMessage();
    }
}
