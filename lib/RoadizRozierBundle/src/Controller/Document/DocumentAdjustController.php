<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentFileReplacer;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class DocumentAdjustController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly FilesystemOperator $documentsStorage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function adjustAction(Request $request, DocumentFileReplacer $documentFileReplacer, Actor $actor, int $documentId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $document = $this->managerRegistry->getRepository(Document::class)->find($documentId);
        if (!$document instanceof Document) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(DocumentVoter::EDIT, $document);
        if (!$document->isLocal()) {
            throw new ResourceNotFoundException('Document is not local');
        }
        // Custom form answer attachments also require reading their answer.
        $this->denyAccessUnlessGranted(DocumentVoter::READ, $document);

        // Build form and handle it
        $fileForm = $this->buildFileForm();
        $fileForm->handleRequest($request);

        // Check if form is valid
        if ($fileForm->isSubmitted() && $fileForm->isValid()) {
            $uploadedFile = $fileForm->get('editDocument')->getData();
            if (!$uploadedFile instanceof UploadedFile) {
                return new JsonResponse([
                    'errors' => ['attachment' => [$this->translator->trans('document.cannot_persist')]],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            // The adjusted image replaces the file; the original one is kept with its raw document.
            $keepPrevious = null !== $document->getRawDocument();
            $check = $documentFileReplacer->check($actor, $document, $uploadedFile, $keepPrevious);
            if (!$check->isValid()) {
                $violation = $check->violations->get(0);

                return new JsonResponse([
                    'errors' => ['attachment' => ['' !== $violation->getMessageTemplate()
                        ? $this->translator->trans($violation->getMessageTemplate(), $violation->getParameters())
                        : (string) $violation->getMessage()]],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $documentFileReplacer->replace($actor, $document, $uploadedFile, $keepPrevious);

            $msg = $this->translator->trans('document.%name%.updated', [
                '%name%' => (string) $document,
            ]);
            $mountPath = $document->getMountPath() ?? throw new \RuntimeException('Document has no mount path.');

            return new JsonResponse([
                'message' => $msg,
                'path' => $this->documentsStorage->publicUrl($mountPath).'?'.\random_int(10, 999),
                'imageWidth' => $document->getImageWidth(),
                'imageHeight' => $document->getImageHeight(),
            ]);
        }

        return $this->render('@RoadizRozier/documents/adjust.html.twig', [
            'file_form' => $fileForm->createView(),
            'document' => $document,
        ]);
    }

    private function buildFileForm(): FormInterface
    {
        $defaults = [
            'editDocument' => null,
        ];

        $builder = $this->createFormBuilder($defaults)
            ->add('editDocument', FileType::class, [
                'label' => 'overwrite.document',
                'required' => false,
                'constraints' => [
                    new File(),
                ],
            ]);

        return $builder->getForm();
    }
}
