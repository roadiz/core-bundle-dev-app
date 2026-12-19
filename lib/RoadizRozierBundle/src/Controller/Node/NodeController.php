<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Node;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Exception\EntityAlreadyExistsException;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\ListManager\SessionListFilters;
use RZ\Roadiz\CoreBundle\Model\NodeCreationDto;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeFactory;
use RZ\Roadiz\CoreBundle\Node\NodeSettingsInput;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use RZ\Roadiz\CoreBundle\Node\TrashManager;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\RozierBundle\Breadcrumbs\BreadcrumbsItemFactoryInterface;
use RZ\Roadiz\RozierBundle\Controller\Ajax\AbstractAjaxController;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Controller\NodeControllerTrait;
use RZ\Roadiz\RozierBundle\Security\LocalPath;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class NodeController extends AbstractController
{
    use NodeControllerTrait;
    use NodeBulkActionTrait;
    use FormViolationsTrait;

    /**
     * @param class-string<AbstractType> $nodeFormTypeClass
     * @param class-string<AbstractType> $addNodeFormTypeClass
     */
    public function __construct(
        private readonly NodeChrootResolver $nodeChrootResolver,
        private readonly NodeFactory $nodeFactory,
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly EntityListManagerFactoryInterface $entityListManagerFactory,
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly LogTrail $logTrail,
        private readonly FormFactoryInterface $formFactory,
        private readonly AllStatusesNodeRepository $allStatusesNodeRepository,
        private readonly TranslationRepository $translationRepository,
        private readonly BreadcrumbsItemFactoryInterface $breadcrumbsItemFactory,
        private readonly string $nodeFormTypeClass,
        private readonly string $addNodeFormTypeClass,
    ) {
    }

    #[\Override]
    protected function getNodeFactory(): NodeFactory
    {
        return $this->nodeFactory;
    }

    #[\Override]
    protected function em(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Node::class) ?? throw new \RuntimeException('No object manager found for Node class.');
    }

    #[\Override]
    protected function createNamedFormBuilder(
        string $name = 'form',
        mixed $data = null,
        array $options = [],
    ): FormBuilderInterface {
        return $this->formFactory->createNamedBuilder(name: $name, data: $data, options: $options);
    }

    #[Route(
        path: '/rz-admin/nodes',
        name: 'nodesHomePage',
    )]
    #[Route(
        path: '/rz-admin/nodes/drafts',
        name: 'nodesHomeDraftPage',
        defaults: ['filter' => 'draft'],
    )]
    #[Route(
        path: '/rz-admin/nodes/pending',
        name: 'nodesHomePendingPage',
        defaults: ['filter' => 'pending'],
    )]
    #[Route(
        path: '/rz-admin/nodes/archived',
        name: 'nodesHomeArchivedPage',
        defaults: ['filter' => 'archived'],
    )]
    #[Route(
        path: '/rz-admin/nodes/deleted',
        name: 'nodesHomeDeletedPage',
        defaults: ['filter' => 'deleted'],
    )]
    #[Route(
        path: '/rz-admin/nodes/shadow',
        name: 'nodesHomeShadowPage',
        defaults: ['filter' => 'shadow'],
    )]
    public function indexAction(Request $request, NodeTagger $nodeTagger, TagManager $tagManager, Actor $actor, ?string $filter = null): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES');
        $translation = $this->getDefaultTranslation();

        /** @var User|null $user */
        $user = $this->getUser();

        $assignation = [];

        switch ($filter) {
            case 'draft':
                $assignation['mainFilter'] = $filter;
                $arrayFilter = [
                    'status' => NodeStatus::DRAFT,
                ];
                break;
            case 'pending':
                $assignation['mainFilter'] = $filter;
                $arrayFilter = [
                    'status' => NodeStatus::PENDING,
                ];
                break;
            case 'archived':
                $assignation['mainFilter'] = $filter;
                $arrayFilter = [
                    'status' => NodeStatus::ARCHIVED,
                ];
                break;
            case 'deleted':
                $assignation['mainFilter'] = $filter;
                $arrayFilter = [
                    'status' => NodeStatus::DELETED,
                ];
                break;
            case 'shadow':
                $assignation['mainFilter'] = $filter;
                $arrayFilter = [
                    'shadow' => true,
                ];
                break;
            default:
                $assignation['mainFilter'] = 'all';
                $arrayFilter = [];
                break;
        }

        if (null !== $user) {
            $arrayFilter['chroot'] = $this->nodeChrootResolver->getChroot($user);
        }

        $listManager = $this->entityListManagerFactory->createAdminEntityListManager(
            Node::class,
            $arrayFilter
        );
        $listManager->setDisplayingNotPublishedNodes(true);
        $listManager->setDisplayingAllNodesStatuses(true);
        $sessionListFilter = new SessionListFilters('node_list_item_per_page');
        $sessionListFilter->handleItemPerPage($request, $listManager);
        $listManager->handle();

        /*
         * Handle bulk tag form
         */
        $tagNodesForm = $this->buildBulkTagForm();
        if (null !== $response = $this->handleTagNodesForm($request, $tagNodesForm, $nodeTagger, $tagManager, $actor)) {
            return $response;
        }
        $assignation['tagNodesForm'] = $tagNodesForm->createView();

        /*
         * Handle bulk status
         */
        if ($this->isGranted('ROLE_ACCESS_NODES_STATUS')) {
            $statusBulkNodes = $this->buildBulkStatusForm($request->getRequestUri());
            $assignation['statusNodesForm'] = $statusBulkNodes->createView();
        }

        /*
         * Handle bulk delete form
         */
        if ('deleted' !== $filter && $this->isGranted('ROLE_ACCESS_NODES_DELETE')) {
            $deleteNodesForm = $this->buildBulkDeleteForm($request->getRequestUri());
            $assignation['deleteNodesForm'] = $deleteNodesForm->createView();
        }

        $assignation['filters'] = $listManager->getAssignation();
        $assignation['translation'] = $translation;
        $assignation['availableTranslations'] = $this->translationRepository->findAll();
        $assignation['nodes'] = $listManager->getEntities();
        $assignation['nodeTypes'] = $this->nodeTypesBag->allVisible();

        return $this->render('@RoadizRozier/nodes/list.html.twig', $assignation);
    }

    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}',
        name: 'nodesEditPage',
        requirements: ['nodeId' => '[0-9]+'],
    )]
    public function editAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            evictCache: true,
            message: 'Node does not exist'
        )]
        Node $node,
        NodeUpdater $nodeUpdater,
        Actor $actor,
    ): Response {
        $assignation = [];
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_SETTING, $node);
        $this->managerRegistry->getManager()->refresh($node);

        $stackTypesForm = $this->buildStackTypesForm($node);
        if (null !== $stackTypesForm) {
            $stackTypesForm->handleRequest($request);
            if ($stackTypesForm->isSubmitted() && $stackTypesForm->isValid()) {
                $type = $this->nodeTypesBag->get((string) $stackTypesForm->get('nodeTypeName')->getData());
                if (null === $type) {
                    $stackTypesForm->addError(new FormError('Node type does not exist.'));
                } else {
                    $nodeUpdater->addStackType($actor, $node, $type);
                    $this->addFlash('confirm', $this->translator->trans(
                        'stack_node.%name%.has_new_type.%type%',
                        [
                            '%name%' => $node->getNodeName(),
                            '%type%' => $type->getDisplayName(),
                        ]
                    ));

                    return $this->redirectToRoute(
                        'nodesEditPage',
                        ['nodeId' => $node->getId()]
                    );
                }
            }
            $assignation['stackTypesForm'] = $stackTypesForm->createView();
        }

        $input = NodeSettingsInput::fromNode($node);
        $form = $this->createForm($this->nodeFormTypeClass, $input, [
            'node' => $node,
            'nodeName' => $node->getNodeName(),
        ]);
        // The home page is a site-wide setting, out of reach of chrooted users.
        if ($form->has('home') && !$this->isGranted(NodeVoter::EDIT_HOME, $node)) {
            $form->remove('home');
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $violations = $nodeUpdater->check($actor, $node, $input)->violations;
            foreach ($violations as $violation) {
                $field = $violation->getPropertyPath();
                ($form->has($field) ? $form->get($field) : $form)->addError(new FormError((string) $violation->getMessage()));
            }
            if (0 === \count($violations)) {
                $nodeUpdater->update($actor, $node, $input);
                $this->addFlash('confirm', $this->translator->trans('node.%name%.updated', [
                    '%name%' => $node->getNodeName(),
                ]));

                return $this->redirectToRoute(
                    'nodesEditPage',
                    ['nodeId' => $node->getId()]
                );
            }
        }

        $translation = $this->getDefaultTranslation();
        $source = $node->getNodeSourcesByTranslation($translation)->first() ?: null;

        if (null === $source) {
            $availableTranslations = $this->translationRepository->findAvailableTranslationsForNode($node);
            $assignation['available_translations'] = $availableTranslations;
        }
        $assignation['node'] = $node;
        $assignation['source'] = $source;
        $assignation['translation'] = $translation;
        $assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/nodes/edit.html.twig', $assignation);
    }

    #[Route(
        path: '/rz-admin/nodes/edit/{nodeId}/stacktype/{typeName}/remove',
        name: 'nodesRemoveStackTypePage',
        requirements: [
            'nodeId' => '[0-9]+',
            'typeName' => '[a-zA-Z]+',
        ],
        methods: ['POST'],
    )]
    public function removeStackTypeAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $node,
        string $typeName,
        NodeUpdater $nodeUpdater,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_SETTING, $node);
        if (!$this->isCsrfTokenValid('remove_stack_type', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Bad CSRF token');
        }

        $type = $this->nodeTypesBag->get($typeName);
        if (null === $type) {
            throw new ResourceNotFoundException(sprintf('NodeType #%s does not exist.', $typeName));
        }

        $nodeUpdater->removeStackType($actor, $node, $type);

        $this->addFlash('confirm', $this->translator->trans(
            'stack_type.%type%.has_been_removed.%name%',
            [
                '%name%' => $node->getNodeName(),
                '%type%' => $type->getDisplayName(),
            ]
        ));

        return $this->redirectToRoute('nodesEditPage', ['nodeId' => $node->getId()]);
    }

    #[Route(
        path: '/rz-admin/nodes/add/{translationId}',
        name: 'nodesAddPage',
        requirements: ['translationId' => '[0-9]+'],
    )]
    public function addAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(translationId)',
            message: 'Translation does not exist'
        )]
        Translation $translation,
        NodeCreator $nodeCreator,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES');

        $node = new Node();

        $chroot = $this->nodeChrootResolver->getChroot($this->getUser());
        if (null !== $chroot) {
            // If user is jailed in a node, prevent moving nodes out.
            $node->setParent($chroot);
        }

        $form = $this->createForm($this->addNodeFormTypeClass, $node, [
            'nodeName' => '',
        ]);
        $this->removeStatusFieldsUnlessGranted($form, $node->getParent());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $node = $this->createFromForm($nodeCreator, $actor, $form, $translation, $node);
                $this->addFlash('confirm', $this->translator->trans(
                    'node.%name%.created',
                    ['%name%' => $node->getNodeName()]
                ));

                return $this->redirectToRoute(
                    'nodesEditSourcePage',
                    [
                        'nodeId' => $node->getId(),
                        'translationId' => $translation->getId(),
                    ]
                );
            } catch (EntityAlreadyExistsException|\InvalidArgumentException $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (ValidationFailedException $e) {
                // A node-type not allowed under the parent.
                $this->addViolations($form, new CheckResult($e->getViolations()));
            }
        }

        return $this->render('@RoadizRozier/nodes/add.html.twig', [
            'translation' => $translation,
            'form' => $form->createView(),
            'nodeTypesCount' => $this->nodeTypesBag->count(),
        ]);
    }

    #[Route(
        path: '/rz-admin/nodes/add-child/{nodeId}',
        name: 'nodesAddChildPage',
        requirements: ['nodeId' => '[0-9]+'],
        defaults: ['nodeId' => null],
    )]
    public function addChildAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Parent node does not exist'
        )]
        ?Node $parentNode,
        NodeCreator $nodeCreator,
        Actor $actor,
    ): Response {
        $translation = $this->getDefaultTranslation();
        $nodeTypesCount = $this->nodeTypesBag->count();

        if (null === $parentNode) {
            $this->denyAccessUnlessGranted(NodeVoter::CREATE_AT_ROOT);
        } else {
            $this->denyAccessUnlessGranted(NodeVoter::CREATE, $parentNode);
        }

        $node = new Node();
        if (null !== $parentNode) {
            $node->setParent($parentNode);
        }

        $form = $this->createForm($this->addNodeFormTypeClass, $node, [
            'nodeName' => '',
        ]);
        $this->removeStatusFieldsUnlessGranted($form, $node->getParent());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $node = $this->createFromForm($nodeCreator, $actor, $form, $translation, $node);
                $this->addFlash('confirm', $this->translator->trans(
                    'child_node.%name%.created',
                    ['%name%' => $node->getNodeName()]
                ));

                return $this->redirectToRoute(
                    'nodesEditSourcePage',
                    [
                        'nodeId' => $node->getId(),
                        'translationId' => $translation->getId(),
                    ]
                );
            } catch (EntityAlreadyExistsException|\InvalidArgumentException $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (ValidationFailedException $e) {
                // A node-type not allowed under the parent.
                $this->addViolations($form, new CheckResult($e->getViolations()));
            }
        }

        return $this->render('@RoadizRozier/nodes/add.html.twig', [
            'translation' => $translation,
            'form' => $form->createView(),
            'parentNode' => $parentNode,
            'nodeTypesCount' => $nodeTypesCount,
        ]);
    }

    /**
     * Creates the node bound to an add form: its flags and status set by the form are kept. Without a visibility
     * field (the default add form), the new node takes its node-type default.
     */
    private function createFromForm(NodeCreator $nodeCreator, Actor $actor, FormInterface $form, TranslationInterface $translation, Node $node): Node
    {
        $nodeType = $this->nodeTypesBag->get($node->getNodeTypeName())
            ?? throw new ResourceNotFoundException(sprintf('Node-type "%s" does not exist.', $node->getNodeTypeName()));

        return $nodeCreator->create($actor, new NodeCreationInput(
            nodeType: $nodeType,
            translation: $translation,
            parent: $node->getParent(),
            title: (string) $form->get('title')->getData(),
            node: $node,
            visible: $form->has('visible') ? $node->isVisible() : null,
        ))->getNode();
    }

    /*
     * Status, lock, shadow and display flags are only set at creation by users allowed to edit node statuses
     * under the new node parent. The new node is not persisted yet: vote on its parent instead.
     * The user chroot itself is excluded from EDIT_STATUS while its children are not,
     * so creating at root or directly under the chroot only requires the status role.
     */
    private function removeStatusFieldsUnlessGranted(FormInterface $form, ?Node $parent): void
    {
        $granted = null === $parent || $parent->getId() === $this->nodeChrootResolver->getChroot($this->getUser())?->getId()
            ? $this->isGranted('ROLE_ACCESS_NODES_STATUS')
            : $this->isGranted(NodeVoter::EDIT_STATUS, $parent);
        if ($granted) {
            return;
        }
        foreach (['status', 'locked', 'shadow', 'visible', 'hideChildren'] as $name) {
            if ($form->has($name)) {
                $form->remove($name);
            }
        }
    }

    #[Route(
        path: '/rz-admin/nodes/delete/{nodeId}',
        name: 'nodesDeletePage',
        requirements: ['nodeId' => '[0-9]+'],
        defaults: ['nodeId' => null],
    )]
    public function deleteAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $node,
        NodeStatusTransitioner $nodeStatusTransitioner,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted(NodeVoter::DELETE, $node);

        if (!$nodeStatusTransitioner->check($actor, $node, 'delete', true)->isValid()) {
            $this->logTrail->publishErrorMessage($request, sprintf('Node #%s cannot be deleted.', $node->getId()), $node);

            return $this->redirectToRoute(
                'nodesEditSourcePage',
                [
                    'nodeId' => $node->getId(),
                    'translationId' => $this->getDefaultTranslation()->getId(),
                ]
            );
        }

        $form = $this->buildDeleteForm($node);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $form->getData()['nodeId'] == $node->getId()
        ) {
            /** @var Node|null $parent */
            $parent = $node->getParent();

            $nodeStatusTransitioner->apply($actor, $node, 'delete', true);

            $this->addFlash('confirm', $this->translator->trans(
                'node.%name%.deleted',
                ['%name%' => $node->getNodeName()]
            ));

            $referrer = $request->query->get('referer');
            // Only local paths: "//host" and "/\host" are external URLs for browsers.
            if (LocalPath::isLocal($referrer)) {
                return $this->redirect($referrer);
            }
            if (null !== $parent) {
                $breadcrumbsItem = $this->breadcrumbsItemFactory->createBreadcrumbsItem($parent);
                if (null !== $breadcrumbsItem) {
                    return $this->redirect(
                        $breadcrumbsItem->url ?? throw new UnprocessableEntityHttpException('Cannot determine parent node URL.')
                    );
                }

                return $this->redirectToRoute(
                    'nodesEditSourcePage',
                    [
                        'nodeId' => $parent->getId(),
                        'translationId' => $this->getDefaultTranslation()->getId(),
                    ]
                );
            }

            return $this->redirectToRoute('nodesHomePage');
        }

        return $this->render('@RoadizRozier/nodes/delete.html.twig', [
            'form' => $form->createView(),
            'node' => $node,
        ]);
    }

    #[Route(
        path: '/rz-admin/nodes/empty-trash',
        name: 'nodesEmptyTrashPage',
    )]
    public function emptyTrashAction(Request $request, TrashManager $trashManager, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted(NodeVoter::EMPTY_TRASH);

        $form = $this->buildEmptyTrashForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $trashManager->emptyTrash($actor);
            $this->addFlash('confirm', $this->translator->trans('node.trash.emptied'));
            foreach ($trashManager->check($actor)->warnings as $warning) {
                $this->addFlash('warning', $warning);
            }

            return $this->redirectToRoute('nodesHomeDeletedPage');
        }

        return $this->render('@RoadizRozier/nodes/emptyTrash.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route(
        path: '/rz-admin/nodes/undelete/{nodeId}',
        name: 'nodesUndeletePage',
        requirements: ['nodeId' => '[0-9]+'],
        defaults: ['nodeId' => null],
    )]
    public function undeleteAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $node,
        NodeStatusTransitioner $nodeStatusTransitioner,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted(NodeVoter::DELETE, $node);

        if (!$nodeStatusTransitioner->check($actor, $node, 'undelete', true)->isValid()) {
            $this->logTrail->publishErrorMessage($request, sprintf('Node #%s cannot be undeleted.', $node->getId()), $node);

            return $this->redirectToRoute(
                'nodesEditSourcePage',
                [
                    'nodeId' => $node->getId(),
                    'translationId' => $this->getDefaultTranslation()->getId(),
                ]
            );
        }
        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $nodeStatusTransitioner->apply($actor, $node, 'undelete', true);

            $this->addFlash('confirm', $this->translator->trans(
                'node.%name%.undeleted',
                ['%name%' => $node->getNodeName()]
            ));

            return $this->redirectToRoute('nodesEditPage', [
                'nodeId' => $node->getId(),
            ]);
        }

        return $this->render('@RoadizRozier/nodes/undelete.html.twig', [
            'node' => $node,
            'form' => $form->createView(),
        ]);
    }

    #[Route(
        path: '/rz-admin/nodes/create',
        name: 'nodesGenerateAndAddNodeAction',
        methods: ['POST'],
        format: 'json',
    )]
    public function generateAndAddNodeAction(
        Request $request,
        #[MapRequestPayload]
        NodeCreationDto $nodeCreationDto,
        NodeCreator $nodeCreator,
        Actor $actor,
        TagRepository $tagRepository,
    ): Response {
        if (!$this->isCsrfTokenValid(AbstractAjaxController::AJAX_TOKEN_INTENTION, $nodeCreationDto->csrfToken)) {
            throw new BadRequestHttpException('Bad CSRF token');
        }

        try {
            $parent = null;
            if ($nodeCreationDto->parentNodeId > 0) {
                $parent = $this->allStatusesNodeRepository->find($nodeCreationDto->parentNodeId)
                    ?? throw new BadRequestHttpException('Parent node does not exist.');
            }
            $nodeType = $this->nodeTypesBag->get($nodeCreationDto->nodeTypeName)
                ?? throw new BadRequestHttpException('Node-type does not exist.');
            // Without translation, use the parent first translation, else the default one.
            $translation = $nodeCreationDto->translationId > 0
                ? $this->translationRepository->find($nodeCreationDto->translationId)
                : (($parent?->getNodeSources()->first() ?: null)?->getTranslation() ?? $this->translationRepository->findDefault());

            $source = $nodeCreator->create($actor, new NodeCreationInput(
                nodeType: $nodeType,
                translation: $translation ?? throw new BadRequestHttpException('Translation does not exist.'),
                parent: $parent,
                tag: $nodeCreationDto->tagId > 0 ? $tagRepository->find($nodeCreationDto->tagId) : null,
                pushToTop: $nodeCreationDto->pushTop,
            ));

            $msg = $this->translator->trans(
                'added.node.%name%',
                [
                    '%name%' => $source->getTitle(),
                ]
            );
            $this->addFlash('confirm', $msg);

            return new JsonResponse(
                [
                    'statusCode' => Response::HTTP_CREATED,
                    'status' => 'success',
                    'responseText' => $msg,
                ],
                Response::HTTP_CREATED,
            );
        } catch (ValidationFailedException $e) {
            $msg = implode(' ', array_map(fn ($violation) => (string) $violation->getMessage(), iterator_to_array($e->getViolations())));
            $this->logTrail->publishErrorMessage($request, $msg);
            throw new UnprocessableEntityHttpException($msg);
        } catch (\Exception $e) {
            $msg = $this->translator->trans($e->getMessage());
            $this->logTrail->publishErrorMessage($request, $msg);
            throw new UnprocessableEntityHttpException($msg);
        }
    }

    #[Route(
        path: '/rz-admin/nodes/publish-all/{nodeId}',
        name: 'nodesPublishAllAction',
        requirements: ['nodeId' => '[0-9]+'],
    )]
    public function publishAllAction(
        Request $request,
        #[MapEntity(
            expr: 'repository.find(nodeId)',
            message: 'Node does not exist'
        )]
        Node $node,
        NodeStatusTransitioner $nodeStatusTransitioner,
        Actor $actor,
    ): Response {
        $this->denyAccessUnlessGranted(NodeVoter::EDIT_STATUS, $node);

        $check = $nodeStatusTransitioner->check($actor, $node, 'publish', true);
        if (!$check->isValid()) {
            $this->logTrail->publishErrorMessage($request, sprintf('Node #%s cannot be published.', $node->getId()), $node);

            return $this->redirectToRoute(
                'nodesEditSourcePage',
                [
                    'nodeId' => $node->getId(),
                    'translationId' => $this->getDefaultTranslation()->getId(),
                ]
            );
        }

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $nodeStatusTransitioner->apply($actor, $node, 'publish', true);

            $this->addFlash('confirm', $this->translator->trans('node.offspring.published'));
            foreach ($check->warnings as $warning) {
                $this->addFlash('warning', $warning);
            }

            return $this->redirectToRoute('nodesEditSourcePage', [
                'nodeId' => $node->getId(),
                'translationId' => $node->getNodeSources()->first() ?
                    $node->getNodeSources()->first()->getTranslation()->getId() :
                    null,
            ]);
        }

        return $this->render('@RoadizRozier/nodes/publishAll.html.twig', [
            'node' => $node,
            'form' => $form->createView(),
        ]);
    }

    protected function getDefaultTranslation(): TranslationInterface
    {
        return $this->translationRepository->findDefault() ?? throw new ResourceNotFoundException('Default translation does not exist');
    }
}
