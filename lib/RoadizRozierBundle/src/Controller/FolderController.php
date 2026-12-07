<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Folder\FolderInput;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Folder\FolderTranslationInput;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Repository\FolderTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\Documents\DocumentArchiver;
use RZ\Roadiz\RozierBundle\Form\FolderTranslationType;
use RZ\Roadiz\RozierBundle\Form\FolderType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\RuntimeError;

#[AsController]
final class FolderController extends AbstractController
{
    public function __construct(
        private readonly DocumentArchiver $documentArchiver,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function indexAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Folder::class
        );
        $listManager->handle();

        return $this->render('@RoadizRozier/folders/list.html.twig', [
            'filters' => $listManager->getAssignation(),
            'folders' => $listManager->getEntities(),
        ]);
    }

    /**
     * Return a creation form for requested folder.
     *
     * @throws RuntimeError
     */
    public function addAction(Request $request, FolderManager $folderManager, Actor $actor, ?int $parentFolderId = null): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $parentFolder = null;
        if (null !== $parentFolderId) {
            $parentFolder = $this->managerRegistry->getRepository(Folder::class)->find($parentFolderId);
            if (null !== $parentFolder) {
                $this->denyAccessUnlessGranted(FolderVoter::CREATE, $parentFolder);
            }
        }
        $input = new FolderInput();
        $form = $this->createForm(FolderType::class, $input, ['data_class' => FolderInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $folderManager->checkCreate($actor, $input, $parentFolder))
        ) {
            $folder = $folderManager->create($actor, $input, $parentFolder);
            $this->addFlash('confirm', $this->translator->trans('folder.%name%.created', ['%name%' => $folder->getFolderName()]));

            return $this->redirectToRoute('foldersHomePage');
        }

        return $this->render('@RoadizRozier/folders/add.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    /**
     * Return a deletion form for requested folder.
     *
     * @throws RuntimeError
     */
    public function deleteAction(Request $request, FolderManager $folderManager, Actor $actor, int $folderId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS_DELETE');

        /** @var Folder|null $folder */
        $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);

        if (null === $folder || $folder->isLocked()) {
            throw new ResourceNotFoundException('Folder does not exist or is locked');
        }
        $this->denyAccessUnlessGranted(FolderVoter::DELETE, $folder);

        $form = $this->createForm(FormType::class, $folder);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $folderManager->checkDelete($actor, $folder))
        ) {
            $name = $folder->getFolderName();
            $folderManager->delete($actor, $folder);
            $this->addFlash('confirm', $this->translator->trans('folder.%name%.deleted', ['%name%' => $name]));

            return $this->redirectToRoute('foldersHomePage');
        }

        return $this->render('@RoadizRozier/folders/delete.html.twig', [
            'form' => $form->createView(),
            'folder' => $folder,
        ]);
    }

    /**
     * Return an edition form for requested folder.
     *
     * @throws RuntimeError
     */
    public function editAction(Request $request, FolderManager $folderManager, Actor $actor, int $folderId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var Folder|null $folder */
        $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);

        if (null === $folder) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(FolderVoter::EDIT, $folder);

        /** @var Translation $translation */
        $translation = $this->managerRegistry
            ->getRepository(Translation::class)
            ->findDefault();

        $input = FolderInput::fromFolder($folder);
        $form = $this->createForm(FolderType::class, $input, ['data_class' => FolderInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $folderManager->checkUpdate($actor, $folder, $input))
        ) {
            $folderManager->update($actor, $folder, $input);
            $this->addFlash('confirm', $this->translator->trans('folder.%name%.updated', ['%name%' => $folder->getFolderName()]));

            return $this->redirectToRoute('foldersEditPage', ['folderId' => $folderId]);
        }

        return $this->render('@RoadizRozier/folders/edit.html.twig', [
            'folder' => $folder,
            'translation' => $translation,
            'form' => $form->createView(),
        ]);
    }

    /**
     * @throws RuntimeError
     */
    public function editTranslationAction(
        Request $request,
        FolderManager $folderManager,
        FolderTranslationRepository $folderTranslationRepository,
        Actor $actor,
        int $folderId,
        int $translationId,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var TranslationRepository $translationRepository */
        $translationRepository = $this->managerRegistry->getRepository(Translation::class);

        /** @var Folder|null $folder */
        $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);

        /** @var Translation|null $translation */
        $translation = $this->managerRegistry->getRepository(Translation::class)->find($translationId);

        if (null === $folder || null === $translation) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(FolderVoter::EDIT, $folder);

        // A missing label is created by FolderManager on save only.
        $existing = $folderTranslationRepository->findOneByFolderAndTranslation($folder, $translation);
        $input = null !== $existing
            ? FolderTranslationInput::fromTranslation($existing)
            : new FolderTranslationInput('' !== $folder->getDirtyFolderName() ? $folder->getDirtyFolderName() : $folder->getFolderName());
        $form = $this->createForm(FolderTranslationType::class, $input, ['data_class' => FolderTranslationInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $folderManager->checkTranslation($actor, $folder, $translation, $input))
        ) {
            $folderManager->updateTranslation($actor, $folder, $translation, $input);
            $this->addFlash('confirm', $this->translator->trans('folder.%name%.updated', ['%name%' => $folder->getFolderName()]));

            return $this->redirectToRoute('foldersEditTranslationPage', [
                'folderId' => $folderId,
                'translationId' => $translationId,
            ]);
        }

        return $this->render('@RoadizRozier/folders/edit.html.twig', [
            'folder' => $folder,
            'translation' => $translation,
            'form' => $form->createView(),
            'available_translations' => $translationRepository->findAll(),
            'translations' => $translationRepository->findAvailableTranslationsForFolder($folder),
        ]);
    }

    /**
     * Reports the violations of a check on the form.
     *
     * @return bool whether the check is valid
     */
    private function addViolations(FormInterface $form, CheckResult $check): bool
    {
        foreach ($check->violations as $violation) {
            $field = $violation->getPropertyPath();
            $target = '' !== $field && $form->has($field) ? $form->get($field) : $form;
            $target->addError(new FormError((string) $violation->getMessage()));
        }

        return $check->isValid();
    }

    /**
     * Return a ZipArchive of requested folder.
     */
    public function downloadAction(int $folderId): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        /** @var Folder|null $folder */
        $folder = $this->managerRegistry->getRepository(Folder::class)->find($folderId);

        if (null === $folder) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(FolderVoter::READ, $folder);

        $documents = $this->managerRegistry
            ->getRepository(Document::class)
            ->findBy([
                'folders' => [$folder],
            ]);
        // Leave out documents the user cannot download (e.g. custom form answer attachments).
        $allowedDocuments = array_filter(
            $documents,
            fn (Document $document) => $this->isGranted(DocumentVoter::DOWNLOAD, $document)
        );
        if ([] === $allowedDocuments && [] !== $documents) {
            throw $this->createAccessDeniedException();
        }
        $documents = $allowedDocuments;

        return $this->documentArchiver->archiveAndServe(
            $documents,
            $folder->getFolderName().'_'.date('YmdHi'),
            true
        );
    }
}
