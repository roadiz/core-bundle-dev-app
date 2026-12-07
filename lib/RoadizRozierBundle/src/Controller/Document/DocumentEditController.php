<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemException;
use RZ\Roadiz\CoreBundle\Document\DocumentFileReplacer;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\DocumentEditType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DocumentEditController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly array $documentPlatforms,
        private readonly TranslatorInterface $translator,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    public function editAction(
        Request $request,
        DocumentUpdater $documentUpdater,
        DocumentFileReplacer $documentFileReplacer,
        Actor $actor,
        int $documentId,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var Document|null $document */
        $document = $this->managerRegistry
            ->getRepository(Document::class)
            ->find($documentId);
        if (null === $document) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(DocumentVoter::EDIT, $document);
        // Custom form answer attachments also require reading their answer.
        $this->denyAccessUnlessGranted(DocumentVoter::READ, $document);

        $input = DocumentUpdateInput::fromDocument($document);
        $form = $this->createForm(DocumentEditType::class, $input, [
            'document' => $document,
            'referer' => $request->get('referer'),
            'document_platforms' => $this->documentPlatforms,
        ]);
        $form->handleRequest($request);

        $newDocumentFile = $form->isSubmitted() ? $form->get('newDocument')->getData() : null;
        if ($newDocumentFile instanceof File) {
            // Checked before anything is saved.
            foreach ($documentFileReplacer->check($actor, $document, $newDocumentFile)->violations as $violation) {
                $form->get('newDocument')->addError(new FormError('' !== $violation->getMessageTemplate()
                    ? $this->translator->trans($violation->getMessageTemplate(), $violation->getParameters())
                    : (string) $violation->getMessage()));
            }
        }

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $documentUpdater->check($actor, $document, $input))
        ) {
            try {
                $wasPrivate = $document->isPrivate();
                $documentUpdater->update($actor, $document, $input);
                if ($wasPrivate !== $document->isPrivate()) {
                    $this->addFlash('confirm', $this->translator->trans(
                        $document->isPrivate() ? 'document.%name%.made_private' : 'document.%name%.made_public',
                        ['%name%' => (string) $document]
                    ));
                }
                if ($newDocumentFile instanceof File) {
                    $documentFileReplacer->replace($actor, $document, $newDocumentFile);
                    $this->addFlash('confirm', $this->translator->trans('document.file.%name%.updated', [
                        '%name%' => (string) $document,
                    ]));
                }
                $this->addFlash('confirm', $this->translator->trans('document.%name%.updated', [
                    '%name%' => (string) $document,
                ]));

                $routeParams = ['documentId' => $document->getId()];
                if ($form->get('referer')->getData()) {
                    $routeParams['referer'] = $form->get('referer')->getData();
                }

                return $this->redirectToRoute('documentsEditPage', $routeParams);
            } catch (FilesystemException|FileException $exception) {
                ($form->has('filename') ? $form->get('filename') : $form)->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('@RoadizRozier/documents/edit.html.twig', [
            'document' => $document,
            'form' => $form->createView(),
            'rawDocument' => $document->getRawDocument(),
        ]);
    }
}
