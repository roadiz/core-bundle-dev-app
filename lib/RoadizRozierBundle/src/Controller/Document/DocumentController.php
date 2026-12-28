<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormAttachmentRemover;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\EntityHandler\DocumentHandler;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\RozierBundle\Breadcrumbs\BreadcrumbRoots;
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
use Symfony\Component\String\UnicodeString;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class DocumentController extends AbstractController
{
    public function __construct(
        private readonly ExplorerItemFactoryInterface $explorerItemFactory,
        private readonly HandlerFactoryInterface $handlerFactory,
        private readonly LoggerInterface $logger,
        private readonly DocumentFactory $documentFactory,
        private readonly TranslatorInterface $translator,
        private readonly ManagerRegistry $managerRegistry,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LogTrail $logTrail,
        private readonly BreadcrumbRoots $breadcrumbRoots,
        private readonly CustomFormAttachmentRemover $attachmentRemover,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function deleteAction(Request $request, int $documentId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS_DELETE');

        /** @var Document|null $document */
        $document = $this->managerRegistry->getRepository(Document::class)->find($documentId);

        if (null === $document) {
            throw $this->createNotFoundException();
        }

        $form = $this->buildDeleteForm($document);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $form->getData()['documentId'] == $document->getId()
        ) {
            try {
                $this->eventDispatcher->dispatch(
                    new DocumentDeletedEvent($document)
                );
                $this->removeAttachmentThumbnails($document);
                $this->managerRegistry->getManager()->remove($document);
                $this->managerRegistry->getManager()->flush();
                $msg = $this->translator->trans('document.%name%.deleted', [
                    '%name%' => (string) $document,
                ]);
                $this->logTrail->publishConfirmMessage($request, $msg, $document);
            } catch (\Exception $e) {
                $msg = $this->translator->trans('document.%name%.cannot_delete', [
                    '%name%' => (string) $document,
                ]);
                $this->logger->error($e->getMessage());
                $this->logTrail->publishErrorMessage($request, $msg, $document);
            }

            return $this->redirectToRoute('documentsHomePage');
        }

        $title = $this->translator->trans(
            'delete.document.%name%',
            ['%name%' => $document->getFilename()]
        );

        return $this->render('@RoadizRozier/ui/patterns/confirm_action.html.twig', [
            'title' => $title,
            'headPath' => '@RoadizRozier/documents/head.html.twig',
            'breadcrumb_parents' => [
                $this->breadcrumbRoots->get('documents'),
                $document,
            ],
            'cancelPath' => $this->generateUrl('documentsHomePage'),
            'alertMessage' => 'are_you_sure.delete.document',
            'form' => $form->createView(),
            'items' => [$document],
        ]);
    }

    public function bulkDeleteAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS_DELETE');

        $documentsIds = $request->get('documents', []);

        if (is_string($documentsIds)) {
            $documentsIds = json_decode($documentsIds, true, flags: JSON_THROW_ON_ERROR);
        }

        if (!is_array($documentsIds) || count($documentsIds) <= 0) {
            throw $this->createNotFoundException('No selected documents to delete.');
        }

        /** @var array<Document> $documents */
        $documents = $this->managerRegistry
            ->getRepository(Document::class)
            ->findBy([
                'id' => $documentsIds,
            ]);

        if (0 === count($documents)) {
            throw $this->createNotFoundException();
        }

        $form = $this->buildBulkDeleteForm($documentsIds);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            foreach ($documents as $document) {
                $this->removeAttachmentThumbnails($document);
                $this->managerRegistry->getManager()->remove($document);
                $msg = $this->translator->trans(
                    'document.%name%.deleted',
                    ['%name%' => (string) $document]
                );
                $this->logTrail->publishConfirmMessage($request, $msg, $document);
            }
            $this->managerRegistry->getManager()->flush();

            return $this->redirectToRoute('documentsHomePage');
        }

        $title = $this->translator->trans('delete.documents');

        return $this->render('@RoadizRozier/ui/patterns/confirm_action.html.twig', [
            'title' => $title,
            'headPath' => '@RoadizRozier/documents/head.html.twig',
            'cancelPath' => $this->generateUrl('documentsHomePage'),
            'breadcrumb_parents' => [$this->breadcrumbRoots->get('documents')],
            'alertMessage' => 'are_you_sure.delete.these.documents',
            'form' => $form->createView(),
            'items' => $documents,
        ]);
    }

    private function removeAttachmentThumbnails(Document $document): void
    {
        // Without id: already deleted with its original, by the same bulk action.
        if (null !== $document->getId() && $document->isCustomFormAttachment()) {
            $this->attachmentRemover->removeThumbnails($document, $this->entityManager);
        }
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
            if ($document->isCustomFormAttachment()) {
                // Custom form answer attachments also require the custom forms role.
                $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
            }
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
            if ($document->isCustomFormAttachment()) {
                // Custom form answer attachments also require the custom forms role.
                $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
            }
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

    public function uploadAction(Request $request, ?int $folderId = null, string $_format = 'html'): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $folder = null;
        if (null !== $folderId && $folderId > 0) {
            $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);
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
                try {
                    $document = $this->uploadDocument($form, $folderId);
                } catch (DocumentTypeNotAllowedException $exception) {
                    $msg = $this->translator->trans('document.type_not_allowed', [
                        '%extension%' => $exception->getExtension(),
                    ]);
                    $this->logTrail->publishErrorMessage($request, $msg);

                    if ($isXhr) {
                        return new JsonResponse([
                            'errors' => ['attachment' => [$msg]],
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
                }

                if (null !== $document) {
                    $msg = $this->translator->trans('document.%name%.uploaded', [
                        '%name%' => (new UnicodeString((string) $document))->truncate(50, '...')->toString(),
                    ]);
                    $this->logTrail->publishConfirmMessage($request, $msg, $document);

                    // Event must be dispatched AFTER flush for async concurrency matters
                    $this->eventDispatcher->dispatch(
                        new DocumentCreatedEvent($document)
                    );

                    if ($isXhr) {
                        $documentModel = $this->explorerItemFactory->createForEntity(
                            $document
                        );

                        return new JsonResponse([
                            'success' => true,
                            'document' => $documentModel->toArray(),
                        ], Response::HTTP_CREATED);
                    }

                    return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
                }
                $msg = $this->translator->trans('document.cannot_persist');
                $this->logTrail->publishErrorMessage($request, $msg, $document);

                if ($isXhr) {
                    throw $this->createNotFoundException($msg);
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

    /**
     * Handle upload form data to create a Document.
     *
     * @throws FilesystemException
     * @throws DocumentTypeNotAllowedException
     */
    private function uploadDocument(FormInterface $data, ?int $folderId = null): ?DocumentInterface
    {
        $folder = null;
        if (null !== $folderId && $folderId > 0) {
            /** @var Folder $folder */
            $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);
        }

        if (empty($data['attachment'])) {
            return null;
        }

        $uploadedFile = $data['attachment']->getData();

        $this->documentFactory->setFile($uploadedFile);
        $this->documentFactory->setFolder($folder);

        if (null === $document = $this->documentFactory->getDocument()) {
            return null;
        }

        $this->managerRegistry->getManager()->flush();

        return $document;
    }
}
