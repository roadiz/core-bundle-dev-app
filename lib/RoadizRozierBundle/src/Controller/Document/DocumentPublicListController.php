<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Document\DocumentFolderLinker;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\ListManager\SessionListFilters;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

class DocumentPublicListController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly FormFactoryInterface $formFactory,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly FolderRepository $folderRepository,
        private readonly array $documentPlatforms,
    ) {
    }

    protected function getFolder(?int $folderId): ?Folder
    {
        if (null === $folderId || $folderId <= 0) {
            return null;
        }

        return $this->folderRepository->find($folderId);
    }

    protected function getPreFilters(Request $request): array
    {
        return [
            'private' => false,
            'raw' => false,
        ];
    }

    public function getAssignation(): array
    {
        return [
            'pageTitle' => 'documents',
            'availablePlatforms' => $this->documentPlatforms,
            'displayPrivateDocuments' => false,
        ];
    }

    public function indexAction(
        Request $request,
        DocumentFolderLinker $documentFolderLinker,
        FolderManager $folderManager,
        DocumentRepository $documentRepository,
        Actor $actor,
        ?int $folderId = null,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');
        $assignation = $this->getAssignation();

        /** @var Translation $translation */
        $translation = $this->managerRegistry
            ->getRepository(Translation::class)
            ->findDefault();

        $prefilters = $this->getPreFilters($request);

        $folder = $this->getFolder($folderId);
        if (null !== $folder) {
            $prefilters['folders'] = [
                $folder,
                // also show documents in child folders
                ...$this->folderRepository->findAllChildrenFromFolder($folder),
            ];
            $assignation['folder'] = $folder;
        }

        $type = $request->query->get('type');
        $embedPlatform = $request->query->get('embedPlatform');

        if (\is_string($type) && '' !== $type) {
            $prefilters['mimeType'] = trim($type);
            $assignation['mimeType'] = trim($type);
        }

        if (\is_string($embedPlatform) && '' !== $embedPlatform) {
            $prefilters['embedPlatform'] = trim($embedPlatform);
            $assignation['embedPlatform'] = trim($embedPlatform);
        }

        /*
         * Handle bulk folder form
         */
        $joinFolderForm = $this->buildLinkFoldersForm();
        $joinFolderForm->handleRequest($request);
        if ($joinFolderForm->isSubmitted() && $joinFolderForm->isValid()) {
            $data = $joinFolderForm->getData();
            $submitFolder = $joinFolderForm->get('submitFolder');
            $submitUnfolder = $joinFolderForm->get('submitUnfolder');
            if ($submitFolder instanceof ClickableInterface && $submitFolder->isClicked()) {
                $msg = $this->joinFolder($data, $documentFolderLinker, $folderManager, $documentRepository, $actor);
            } elseif ($submitUnfolder instanceof ClickableInterface && $submitUnfolder->isClicked()) {
                $msg = $this->leaveFolder($data, $documentFolderLinker, $documentRepository, $actor);
            } else {
                $msg = $this->translator->trans('wrong.request');
            }

            $this->addFlash('confirm', $msg);

            return $this->redirectToRoute(
                'documentsHomePage',
                ['folderId' => $folderId]
            );
        }
        $assignation['joinFolderForm'] = $joinFolderForm->createView();

        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Document::class,
            $prefilters,
            ['createdAt' => 'DESC']
        );
        $sessionListFilter = new SessionListFilters('documents_item_per_page', 50);
        $sessionListFilter->handleItemPerPage($request, $listManager);
        $listManager->handle();

        $assignation['filters'] = $listManager->getAssignation();
        $assignation['documents'] = $listManager->getEntities();
        $assignation['translation'] = $translation;
        $assignation['thumbnailFormat'] = [
            'quality' => 50,
            'crop' => '1:1',
            'width' => 128,
            'sharpen' => 5,
            'inline' => false,
            'picture' => true,
            'controls' => false,
            'loading' => 'lazy',
        ];

        return $this->render($this->getListingTemplate($request), $assignation);
    }

    protected function getListingTemplate(Request $request): string
    {
        if ('1' === $request->query->get('list')) {
            return '@RoadizRozier/documents/list-table.html.twig';
        }

        return '@RoadizRozier/documents/list.html.twig';
    }

    private function buildLinkFoldersForm(): FormInterface
    {
        $builder = $this->formFactory->createNamedBuilder('folderForm')
            ->add('documentsId', HiddenType::class, [
                'attr' => ['class' => 'bulk-form-value'],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ])
            ->add('folderPaths', TextType::class, [
                'label' => false,
                'attr' => [
                    'class' => 'rz-folder-autocomplete',
                    'placeholder' => 'list.folders.to_link',
                ],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ])
            ->add('submitFolder', SubmitType::class, [
                'label' => false,
                'attr' => [
                    'class' => 'uk-button uk-button-primary',
                    'title' => 'link.folders',
                    'data-uk-tooltip' => '{animation:true}',
                ],
            ])
            ->add('submitUnfolder', SubmitType::class, [
                'label' => false,
                'attr' => [
                    'class' => 'uk-button',
                    'title' => 'unlink.folders',
                    'data-uk-tooltip' => '{animation:true}',
                ],
            ]);

        return $builder->getForm();
    }

    /**
     * @return string Status message
     */
    private function joinFolder(
        array $data,
        DocumentFolderLinker $documentFolderLinker,
        FolderManager $folderManager,
        DocumentRepository $documentRepository,
        Actor $actor,
    ): string {
        $documents = $this->findDocuments($data, $documentRepository);
        $folderPaths = \is_array($data['folderPaths']) ? $data['folderPaths'] : explode(',', (string) $data['folderPaths']);
        $folderPaths = array_filter($folderPaths);
        if ([] === $documents || [] === $folderPaths) {
            return $this->translator->trans('no_documents.linked_to.folders');
        }

        // Documents are checked before any folder of the paths is created.
        $documentFolderLinker->checkLink($actor, $documents, []);
        foreach ($folderPaths as $path) {
            $check = $folderManager->checkFindOrCreateByPath($actor, (string) $path);
            if (!$check->isValid()) {
                return (string) $check->violations->get(0)->getMessage();
            }
        }
        $folders = [];
        foreach ($folderPaths as $path) {
            $folder = $folderManager->findOrCreateByPath($actor, (string) $path);
            if (null !== $folder) {
                $folders[] = $folder;
            }
        }
        $documentFolderLinker->link($actor, $documents, $folders);

        return $this->translator->trans('documents.linked_to.folders');
    }

    /**
     * @return string Status message
     */
    private function leaveFolder(
        array $data,
        DocumentFolderLinker $documentFolderLinker,
        DocumentRepository $documentRepository,
        Actor $actor,
    ): string {
        $documents = $this->findDocuments($data, $documentRepository);
        $folders = [];
        foreach (array_filter(explode(',', (string) $data['folderPaths'])) as $path) {
            $folder = $this->folderRepository->findByPath($path);
            if (null !== $folder) {
                $folders[] = $folder;
            }
        }
        if ([] === $documents || [] === $folders) {
            return $this->translator->trans('no_documents.removed_from.folders');
        }
        $documentFolderLinker->unlink($actor, $documents, $folders);

        return $this->translator->trans('documents.removed_from.folders');
    }

    /**
     * @return list<Document>
     */
    private function findDocuments(array $data, DocumentRepository $documentRepository): array
    {
        if (empty($data['documentsId'])) {
            return [];
        }
        $ids = json_decode((string) $data['documentsId'], true, flags: JSON_THROW_ON_ERROR);

        if (!\is_array($ids)) {
            return [];
        }

        return $documentRepository->findByIds(array_values(array_map(intval(...), array_filter($ids, is_numeric(...)))));
    }
}
