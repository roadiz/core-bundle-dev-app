<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\DocumentLimitationsType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DocumentLimitationController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function limitationsAction(Request $request, DocumentUpdater $documentUpdater, Actor $actor, Document $document): Response
    {
        $this->denyAccessUnlessGranted(DocumentVoter::EDIT_LIMITATIONS, $document);

        $input = DocumentUpdateInput::fromDocument($document);
        $form = $this->createForm(DocumentLimitationsType::class, $input, [
            'data_class' => DocumentUpdateInput::class,
            'referer' => $request->get('referer'),
        ]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $documentUpdater->check($actor, $document, $input))
        ) {
            $documentUpdater->update($actor, $document, $input);
            $this->addFlash('confirm', $this->translator->trans('document.%name%.updated', [
                '%name%' => (string) $document,
            ]));

            return $this->redirectToRoute('documentsLimitationsPage', ['id' => $document->getId()]);
        }

        return $this->render('@RoadizRozier/documents/limitations.html.twig', [
            'document' => $document,
            'rawDocument' => $document->getRawDocument(),
            'form' => $form->createView(),
        ]);
    }
}
