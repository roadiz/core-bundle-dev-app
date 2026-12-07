<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Document\DocumentTranslationInput;
use RZ\Roadiz\CoreBundle\Document\DocumentTranslationVersionReverter;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\DocumentTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\DocumentTranslationType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\RuntimeError;

#[AsController]
final class DocumentTranslationController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ManagerRegistry $managerRegistry,
        private readonly FormFactoryInterface $formFactory,
    ) {
    }

    /**
     * @throws RuntimeError
     */
    public function editAction(
        Request $request,
        DocumentUpdater $documentUpdater,
        DocumentTranslationVersionReverter $versionReverter,
        DocumentTranslationRepository $documentTranslationRepository,
        UserLogEntryRepository $userLogEntryRepository,
        Actor $actor,
        int $documentId,
        ?int $translationId = null,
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

        $translationRepository = $this->managerRegistry->getRepository(Translation::class);
        $translation = null === $translationId ? $translationRepository->findDefault() : $translationRepository->find($translationId);
        if (!$translation instanceof Translation) {
            throw new ResourceNotFoundException();
        }
        $routeParams = ['documentId' => $document->getId(), 'translationId' => $translation->getId()];

        // A missing translation is created by DocumentUpdater on save only.
        $documentTr = $documentTranslationRepository->findOneByDocumentAndTranslation($document, $translation);
        $input = DocumentTranslationInput::fromTranslation($documentTr);
        $assignation = [];
        $readOnly = false;

        if (null !== $documentTr && $this->isGranted('ROLE_ACCESS_VERSIONS')) {
            $assignation['versions'] = $userLogEntryRepository->getLogEntries($documentTr);
            $versionNumber = $request->query->get('version');
            if (\is_numeric($versionNumber) && (int) $versionNumber > 0) {
                $versionNumber = (int) $versionNumber;
                // Previewed from the versioned values: the translation itself is left untouched.
                $input = $versionReverter->versionInput($actor, $documentTr, $versionNumber)
                    ?? throw new ResourceNotFoundException();
                $readOnly = true;
                $assignation['currentVersionNumber'] = $versionNumber;
                foreach ($assignation['versions'] as $log) {
                    if ($log->getVersion() === $versionNumber) {
                        $assignation['currentVersion'] = $log;
                    }
                }
                $revertForm = $this->formFactory->createNamedBuilder('revertVersion')
                    ->add('version', HiddenType::class, ['data' => $versionNumber])
                    ->getForm();
                $revertForm->handleRequest($request);
                if ($revertForm->isSubmitted() && $revertForm->isValid()) {
                    $check = $versionReverter->check($actor, $documentTr, $versionNumber);
                    foreach ($check->violations as $violation) {
                        $revertForm->addError(new FormError((string) $violation->getMessage()));
                    }
                    if ($check->isValid()) {
                        $versionReverter->revert($actor, $documentTr, $versionNumber);
                        $this->addFlash('confirm', $this->translator->trans('document.translation.%name%.updated', [
                            '%name%' => (string) $document,
                        ]));

                        return $this->redirectToRoute('documentsMetaPage', $routeParams);
                    }
                }
                $assignation['revertForm'] = $revertForm->createView();
            }
        }

        $form = $this->createForm(DocumentTranslationType::class, $input, [
            'data_class' => DocumentTranslationInput::class,
            'referer' => $request->get('referer'),
            'disabled' => $readOnly,
        ]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $documentUpdater->checkTranslation($actor, $document, $translation, $input))
        ) {
            $documentUpdater->updateTranslation($actor, $document, $translation, $input);
            $this->addFlash('confirm', $this->translator->trans('document.translation.%name%.updated', [
                '%name%' => (string) $document,
            ]));
            if ($form->get('referer')->getData()) {
                $routeParams['referer'] = $form->get('referer')->getData();
            }

            return $this->redirectToRoute('documentsMetaPage', $routeParams);
        }

        return $this->render('@RoadizRozier/document-translations/edit.html.twig', [
            ...$assignation,
            'document' => $document,
            'translation' => $translation,
            'documentTr' => $documentTr,
            'available_translations' => $translationRepository->findAll(),
            'readOnly' => $readOnly,
            'form' => $form->createView(),
        ]);
    }
}
