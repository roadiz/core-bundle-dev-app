<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Tag;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Form\Error\FormErrorSerializer;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Repository\TagTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Tag\TagInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationVersionReverter;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\TagTranslationType;
use RZ\Roadiz\RozierBundle\Form\TagType;
use RZ\Roadiz\RozierBundle\Security\LocalPath;
use RZ\Roadiz\RozierBundle\Widget\TreeWidgetFactory;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class TagController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly FormFactoryInterface $formFactory,
        private readonly FormErrorSerializer $formErrorSerializer,
        private readonly TreeWidgetFactory $treeWidgetFactory,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/rz-admin/tags',
        name: 'tagsHomePage',
        methods: ['GET'],
    )]
    public function indexAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TAGS');

        $assignation = [];
        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Tag::class
        );
        $listManager->setDisplayingNotPublishedNodes(true);
        $listManager->handle();

        if ($this->isGranted('ROLE_ACCESS_TAGS_DELETE')) {
            $deleteTagsForm = $this->buildBulkDeleteForm($request->getRequestUri());
            $assignation['deleteTagsForm'] = $deleteTagsForm->createView();
        }

        $assignation['filters'] = $listManager->getAssignation();
        $assignation['tags'] = $listManager->getEntities();

        return $this->render('@RoadizRozier/tags/list.html.twig', $assignation);
    }

    /**
     * Return an edition form for current translated tag.
     */
    #[Route(
        path: '/rz-admin/tags/edit/{tagId}',
        name: 'tagsEditPage',
        requirements: ['tagId' => '\d+'],
        defaults: ['translationId' => null],
    )]
    #[Route(
        path: '/rz-admin/tags/edit/{tagId}/translation/{translationId}',
        name: 'tagsEditTranslatedPage',
        requirements: ['tagId' => '\d+', 'translationId' => '\d+'],
    )]
    public function editTranslatedAction(
        Request $request,
        TagManager $tagManager,
        TagTranslationVersionReverter $versionReverter,
        TagTranslationRepository $tagTranslationRepository,
        UserLogEntryRepository $userLogEntryRepository,
        Actor $actor,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $tag,
        #[MapEntity(
            expr: 'translationId ? repository.find(translationId) : repository.findDefault()',
        )]
        Translation $translation,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::EDIT, $tag);
        $routeParams = ['tagId' => $tag->getId(), 'translationId' => $translation->getId()];

        // A missing translation is created by TagManager on save only, named after another translation.
        $tagTranslation = $tagTranslationRepository->findOneByTagAndTranslation($tag, $translation);
        $baseTranslation = $tag->getTranslatedTags()->first();
        $input = null !== $tagTranslation
            ? TagTranslationInput::fromTranslation($tagTranslation)
            : new TagTranslationInput(false !== $baseTranslation ? $baseTranslation->getName() : $tag->getTagName());
        $assignation = [];
        $readOnly = false;

        if (null !== $tagTranslation && $this->isGranted('ROLE_ACCESS_VERSIONS')) {
            $assignation['versions'] = $userLogEntryRepository->getLogEntries($tagTranslation);
            $versionNumber = $request->query->get('version');
            if (\is_numeric($versionNumber) && (int) $versionNumber > 0) {
                $versionNumber = (int) $versionNumber;
                // Previewed from the versioned values: the translation itself is left untouched.
                $input = $versionReverter->versionInput($actor, $tagTranslation, $versionNumber)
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
                    $check = $versionReverter->check($actor, $tagTranslation, $versionNumber);
                    foreach ($check->violations as $violation) {
                        $revertForm->addError(new FormError((string) $violation->getMessage()));
                    }
                    if ($check->isValid()) {
                        $versionReverter->revert($actor, $tagTranslation, $versionNumber);
                        $this->addFlash('confirm', $this->translator->trans('tag.%name%.updated', ['%name%' => $tagTranslation->getName()]));

                        return $this->redirectToRoute('tagsEditTranslatedPage', $routeParams);
                    }
                }
                $assignation['revertForm'] = $revertForm->createView();
            }
        }

        $form = $this->createForm(TagTranslationType::class, $input, [
            'tagName' => $tag->getTagName(),
            'disabled' => $readOnly,
        ]);
        $form->handleRequest($request);
        $isJsonRequest =
            $request->isXmlHttpRequest()
            || \in_array('application/json', $request->getAcceptableContentTypes())
        ;

        if ($form->isSubmitted()) {
            if ($form->isValid() && $this->addViolations($form, $tagManager->checkTranslation($actor, $tag, $translation, $input))) {
                $tagManager->updateTranslation($actor, $tag, $translation, $input);
                $this->addFlash('confirm', $this->translator->trans('tag.%name%.updated', ['%name%' => $input->name]));

                /*
                 * Force redirect to avoid resending form when refreshing page
                 */
                if (!$isJsonRequest) {
                    return $this->redirectToRoute('tagsEditTranslatedPage', $routeParams);
                }

                return new JsonResponse([
                    'status' => 'success',
                    'errors' => [],
                ], Response::HTTP_PARTIAL_CONTENT);
            }

            /*
             * Handle errors when Ajax POST requests
             */
            if ($isJsonRequest) {
                $errors = $this->formErrorSerializer->getErrorsAsArray($form);

                return new JsonResponse([
                    'status' => 'fail',
                    'errors' => $errors,
                    'message' => $this->translator->trans('form_has_errors.check_you_fields'),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        /** @var TranslationRepository $translationRepository */
        $translationRepository = $this->managerRegistry->getRepository(Translation::class);

        return $this->render('@RoadizRozier/tags/edit.html.twig', [
            ...$assignation,
            'tag' => $tag,
            'translation' => $translation,
            'translatedTag' => $tagTranslation,
            'available_translations' => $translationRepository->findAll(),
            'translations' => $translationRepository->findAvailableTranslationsForTag($tag),
            'form' => $form->createView(),
            'readOnly' => $readOnly,
        ]);
    }

    #[Route(
        path: '/rz-admin/tags/bulk-delete',
        name: 'tagsBulkDeletePage'
    )]
    public function bulkDeleteAction(Request $request, TagManager $tagManager, TagRepository $tagRepository, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TAGS_DELETE');

        if (empty($request->get('deleteForm')['tagsIds'])) {
            throw new ResourceNotFoundException();
        }

        $tagsIds = trim((string) $request->get('deleteForm')['tagsIds']);
        $tagsIds = \json_decode($tagsIds, true, flags: JSON_THROW_ON_ERROR);
        $tagsIds = array_filter($tagsIds);

        $tags = $tagRepository->findByIds($tagsIds);

        if (0 === count($tags)) {
            throw new ResourceNotFoundException();
        }

        $form = $this->buildBulkDeleteForm(
            $request->get('deleteForm')['referer'],
            $tagsIds
        );
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $msg = $this->bulkDeleteTags($form->getData(), $tagManager, $tagRepository, $actor);
            if (null !== $msg) {
                $this->addFlash('confirm', $msg);
            }

            if (!empty($form->getData()['referer'])) {
                return $this->redirect($form->getData()['referer']);
            }

            return $this->redirectToRoute('tagsHomePage');
        }

        $assignation = [];
        $assignation['tags'] = $tags;
        $assignation['form'] = $form->createView();

        if (!empty($request->get('deleteForm')['referer'])) {
            $assignation['referer'] = $request->get('deleteForm')['referer'];
        }

        return $this->render('@RoadizRozier/tags/bulkDelete.html.twig', $assignation);
    }

    #[Route(
        path: '/rz-admin/tags/add',
        name: 'tagsAddPage'
    )]
    public function addAction(Request $request, TagManager $tagManager, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TAGS');

        $translation = $this->managerRegistry->getRepository(Translation::class)->findDefault();

        if (null === $translation) {
            throw new ResourceNotFoundException();
        }

        $input = new TagInput();
        $form = $this->createForm(TagType::class, $input, ['data_class' => TagInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $tagManager->checkCreate($actor, $input))
        ) {
            $tag = $tagManager->create($actor, $input);
            $this->addFlash('confirm', $this->translator->trans('tag.%name%.created', ['%name%' => $tag->getTagName()]));

            return $this->redirectToRoute('tagsHomePage');
        }

        return $this->render('@RoadizRozier/tags/add.html.twig', [
            'form' => $form->createView(),
            'translation' => $translation,
        ]);
    }

    #[Route(
        path: '/rz-admin/tags/edit/{tagId}/settings',
        name: 'tagsSettingsPage',
        requirements: ['tagId' => '\d+'],
    )]
    public function editSettingsAction(
        Request $request,
        TagManager $tagManager,
        Actor $actor,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $tag,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::EDIT, $tag);

        $translation = $this->managerRegistry->getRepository(Translation::class)->findDefault();

        $input = TagInput::fromTag($tag);
        $form = $this->createForm(TagType::class, $input, [
            'data_class' => TagInput::class,
            'tagName' => $tag->getTagName(),
        ]);

        $form->handleRequest($request);
        $isJsonRequest =
            $request->isXmlHttpRequest()
            || \in_array('application/json', $request->getAcceptableContentTypes())
        ;

        if ($form->isSubmitted()) {
            if ($form->isValid() && $this->addViolations($form, $tagManager->checkUpdate($actor, $tag, $input))) {
                $tagManager->update($actor, $tag, $input);
                $this->addFlash('confirm', $this->translator->trans('tag.%name%.updated', ['%name%' => $tag->getTagName()]));

                /*
                 * Force redirect to avoid resending form when refreshing page
                 */
                return $this->redirectToRoute(
                    'tagsSettingsPage',
                    ['tagId' => $tag->getId()]
                );
            }
            /*
             * Handle errors when Ajax POST requests
             */
            if ($isJsonRequest) {
                $errors = $this->formErrorSerializer->getErrorsAsArray($form);

                return new JsonResponse([
                    'status' => 'fail',
                    'errors' => $errors,
                    'message' => $this->translator->trans('form_has_errors.check_you_fields'),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        return $this->render('@RoadizRozier/tags/settings.html.twig', [
            'tag' => $tag,
            'form' => $form->createView(),
            'translation' => $translation,
        ]);
    }

    #[Route(
        path: '/rz-admin/tags/tree/{tagId}',
        name: 'tagsTreePage',
        requirements: ['tagId' => '\d+'],
        defaults: ['translationId' => null],
    )]
    public function treeAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $tag,
        #[MapEntity(
            expr: 'translationId ? repository.find(translationId) : repository.findDefault()',
        )]
        Translation $translation,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::READ, $tag);

        $widget = $this->treeWidgetFactory->createTagTree($tag, $translation);

        return $this->render('@RoadizRozier/tags/tree.html.twig', [
            'tag' => $tag,
            'translation' => $translation,
            'specificTagTree' => $widget,
        ]);
    }

    /**
     * Return a deletion form for requested tag.
     */
    #[Route(
        path: '/rz-admin/tags/delete/{tagId}',
        name: 'tagsDeletePage',
        requirements: ['tagId' => '\d+'],
    )]
    public function deleteAction(
        Request $request,
        TagManager $tagManager,
        Actor $actor,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $tag,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_TAGS_DELETE');

        if ($tag->isLocked()) {
            throw new ResourceNotFoundException();
        }
        $this->denyAccessUnlessGranted(TagVoter::DELETE, $tag);

        $form = $this->buildDeleteForm($tag);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $form->getData()['tagId'] == $tag->getId()
            && $this->addViolations($form, $tagManager->checkDelete($actor, $tag))
        ) {
            $name = $tag->getTranslatedTags()->first() ? $tag->getTranslatedTags()->first()->getName() : $tag->getTagName();
            $tagManager->delete($actor, $tag);
            $this->addFlash('confirm', $this->translator->trans('tag.%name%.deleted', ['%name%' => $name]));

            return $this->redirectToRoute('tagsHomePage');
        }

        return $this->render('@RoadizRozier/tags/delete.html.twig', [
            'tag' => $tag,
            'form' => $form->createView(),
        ]);
    }

    #[Route(
        path: '/rz-admin/tags/add-child/{tagId}',
        name: 'tagsAddChildPage',
        requirements: ['tagId' => '\d+'],
        defaults: ['translationId' => null],
    )]
    public function addChildAction(
        Request $request,
        TagManager $tagManager,
        Actor $actor,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $parentTag,
        #[MapEntity(
            expr: 'translationId ? repository.find(translationId) : repository.findDefault()',
        )]
        Translation $translation,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::CREATE, $parentTag);

        $input = new TagInput();
        $form = $this->createForm(TagType::class, $input, ['data_class' => TagInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $tagManager->checkCreate($actor, $input, $parentTag))
        ) {
            $tag = $tagManager->create($actor, $input, $parentTag);
            $this->addFlash('confirm', $this->translator->trans('child.tag.%name%.created', ['%name%' => $tag->getTagName()]));

            return $this->redirectToRoute(
                'tagsEditPage',
                ['tagId' => $tag->getId()]
            );
        }

        return $this->render('@RoadizRozier/tags/add.html.twig', [
            'form' => $form->createView(),
            'parentTag' => $parentTag,
            'translation' => $translation,
        ]);
    }

    #[Route(
        path: '/rz-admin/tags/edit/{tagId}/nodes',
        name: 'tagsEditNodesPage',
        requirements: ['tagId' => '\d+'],
    )]
    public function editNodesAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(tagId)',
            evictCache: true,
        )]
        Tag $tag,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::READ, $tag);

        $translation = $this->managerRegistry->getRepository(Translation::class)->findDefault();

        /*
         * Manage get request to filter list
         */
        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Node::class,
            [
                'tags' => $tag,
            ]
        );
        $listManager->setDisplayingNotPublishedNodes(true);
        $listManager->handle();

        return $this->render('@RoadizRozier/tags/nodes.html.twig', [
            'tag' => $tag,
            'filters' => $listManager->getAssignation(),
            'nodes' => $listManager->getEntities(),
            'translation' => $translation,
        ]);
    }

    private function buildDeleteForm(Tag $tag): FormInterface
    {
        $builder = $this->createFormBuilder()
            ->add('tagId', HiddenType::class, [
                'data' => $tag->getId(),
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ]);

        return $builder->getForm();
    }

    private function buildBulkDeleteForm(
        ?string $referer = null,
        array $tagsIds = [],
    ): FormInterface {
        $builder = $this->formFactory
            ->createNamedBuilder('deleteForm')
            ->add('tagsIds', HiddenType::class, [
                'data' => \json_encode($tagsIds, flags: JSON_THROW_ON_ERROR),
                'attr' => ['class' => 'bulk-form-value'],
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                ],
            ]);

        if (LocalPath::isLocal($referer)) {
            $builder->add('referer', HiddenType::class, [
                'data' => $referer,
            ]);
        }

        return $builder->getForm();
    }

    /**
     * Locked tags are skipped, and so are tags with a descendant that cannot be deleted. Selected descendants of
     * another deleted tag are deleted with it.
     *
     * @return string|null the confirmation message, null when nothing was deleted
     */
    private function bulkDeleteTags(array $data, TagManager $tagManager, TagRepository $tagRepository, Actor $actor): ?string
    {
        if (empty($data['tagsIds'])) {
            return $this->translator->trans('wrong.request');
        }

        $tagsIds = trim((string) $data['tagsIds']);
        $tagsIds = \json_decode($tagsIds, true, flags: JSON_THROW_ON_ERROR);
        $tagsIds = array_filter($tagsIds);

        $tags = array_values(array_filter($tagRepository->findByIds($tagsIds), fn (Tag $tag) => !$tag->isLocked()));
        // Shallowest first: a selected tag is checked only when none of its ancestors is deleted.
        usort($tags, fn (Tag $a, Tag $b) => \count($a->getParents()) <=> \count($b->getParents()));

        $deletable = [];
        foreach ($tags as $tag) {
            foreach ($tag->getParents() as $ancestor) {
                if (\in_array($ancestor, $deletable, true)) {
                    continue 2;
                }
            }
            $check = $tagManager->checkDelete($actor, $tag);
            if ($check->isValid()) {
                $deletable[] = $tag;
                continue;
            }
            foreach ($check->violations as $violation) {
                $this->addFlash('error', (string) $violation->getMessage());
            }
        }
        foreach ($deletable as $tag) {
            $tagManager->delete($actor, $tag);
        }

        return [] === $deletable ? null : $this->translator->trans('tags.bulk.deleted');
    }
}
