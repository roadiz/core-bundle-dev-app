<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait;
use RZ\Roadiz\CoreBundle\Workflow\NodeWorkflow;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Base AbstractAdminWithBulkController for listing NodesSources of the same node-type.
 *
 * @template TEntity of NodesSources
 * @template TInputDto of object
 *
 * @extends AbstractAdminWithBulkController<TEntity>
 */
abstract class AbstractSingleNodeTypeController extends AbstractAdminWithBulkController
{
    use FormViolationsTrait;

    protected ?Tag $tag = null;
    protected ?Node $shadowContainer = null;

    public function __construct(
        protected readonly UniqueNodeGenerator $uniqueNodeGenerator,
        protected readonly NodeTypes $nodeTypes,
        protected readonly TranslationRepository $translationRepository,
        protected readonly AllStatusesNodeRepository $nodeRepository,
        protected readonly NodeNamePolicyInterface $nodeNamePolicy,
        protected readonly NodeWorkflow $workflow,
        protected readonly HandlerFactoryInterface $handlerFactory,
        FormFactoryInterface $formFactory,
        UrlGeneratorInterface $urlGenerator,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        TranslatorInterface $translator,
        LogTrail $logTrail,
        EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct($formFactory, $urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
    }

    /**
     * @return NodesSourcesRepository<TEntity>
     */
    #[\Override]
    protected function getRepository(): ObjectRepository
    {
        /** @var NodesSourcesRepository<TEntity> $repository */
        $repository = $this->managerRegistry->getRepository($this->getEntityClass());
        $repository->setDisplayingNotPublishedNodes(true);

        return $repository;
    }

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->tag = null;
        $this->shadowContainer = null;
    }

    #[\Override]
    protected function additionalAssignation(Request $request): void
    {
        parent::additionalAssignation($request);

        $this->tag = null;

        if (!empty($request->query->get('tag'))) {
            $this->tag = $this->managerRegistry
                ->getRepository(Tag::class)
                ->find((int) $request->query->get('tag'));
            $this->assignation['currentTag'] = $this->tag;
        }

        $this->assignation['tags'] = $this->getUsedTags();

        // Only offer the bulk actions the user may run (see bulkPublishAction() and bulkDeleteAction()).
        if (!$this->isGranted('ROLE_ACCESS_NODES_STATUS')) {
            unset($this->assignation['bulkPublishForm'], $this->assignation['bulkUnpublishForm']);
        }
        if (!$this->isGranted('ROLE_ACCESS_NODES_DELETE')) {
            unset($this->assignation['bulkDeleteForm']);
        }
        $this->assignation['shadowTitle'] = false !== $this->getShadowContainer()->getNodeSources()->first()
            ? $this->getShadowContainer()->getNodeSources()->first()->getTitle()
            : $this->getShadowContainer()->getNodeName();
    }

    /**
     * @return array<string, array<Tag>>
     */
    protected function getUsedTags(): array
    {
        /** @var QueryBuilder $tagQb */
        $tagQb = $this->managerRegistry->getRepository(Tag::class)->createQueryBuilder('t');

        /** @var Tag[] $tags */
        $tags = $tagQb
            ->innerJoin('t.nodesTags', 'nt')
            ->innerJoin('nt.node', 'n')
            ->andWhere($tagQb->expr()->eq('n.nodeTypeName', ':nodeTypeName'))
            ->andWhere($tagQb->expr()->lte('n.status', ':status'))
            ->addOrderBy('t.position', 'ASC')
            ->setParameter('nodeTypeName', $this->getNodeTypeName())
            ->setParameter('status', NodeStatus::PUBLISHED)
            ->getQuery()
            ->getResult();

        $groupedTags = [];
        foreach ($tags as $tag) {
            $group = $tag->getParent()?->getName() ?? 'Other';
            if (!array_key_exists($group, $groupedTags)) {
                $groupedTags[$group] = [];
            }
            $groupedTags[$group][] = $tag;
        }

        return $groupedTags;
    }

    /**
     * @return TEntity A new empty node source, not flushed
     */
    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        // @phpstan-ignore-next-line
        return $this->uniqueNodeGenerator->generate(
            $this->nodeTypes->get($this->getNodeTypeName()) ?? throw new \RuntimeException(sprintf('Node type %s is not defined.', $this->getNodeTypeName())),
            $this->translationRepository->findDefault() ?? throw new \RuntimeException('No default translation found.'),
            $this->getShadowContainer(),
            pushToTop: false, // Do not push to top, it would update all presentations updateAt date
            flush: false,
        );
    }

    /**
     * Duplicates the template node next to it, for the current user: it needs DUPLICATE on the template
     * and CREATE on its parent.
     *
     * @param TEntity $template
     *
     * @return TEntity A new duplicated node source, flushed
     */
    protected function createFromDuplication(NodesSources $template): NodesSources
    {
        // Do not renumber the siblings: it would update every item of the shadow container.
        $duplicatedNode = $this->container->get(NodeDuplicatorService::class)->duplicate($this->getActor(), $template->getNode(), cleanPositions: false);

        // @phpstan-ignore-next-line
        return $duplicatedNode->getNodeSources()->first() ?: throw new \RuntimeException('Duplicated node has no source.');
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return mb_strtolower($this->getNodeTypeName());
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        throw new \LogicException('Use default node CRUD routes');
    }

    protected function getShadowContainer(): Node
    {
        // A missing container node is a content issue (not created yet, renamed): not found, not a server error.
        $this->shadowContainer ??= $this->nodeRepository->findOneByNodeName($this->getShadowRootNodeName()) ?? throw new NotFoundHttpException(sprintf('No shadow root node "%s" found.', $this->getShadowRootNodeName()));

        return $this->shadowContainer;
    }

    #[\Override]
    protected function getDefaultCriteria(Request $request): array
    {
        $criteria = [
            'node.parent' => $this->getShadowContainer(),
            'translation' => $this->translationRepository->findDefault() ?? throw new \RuntimeException('No default translation found.'),
        ];
        if (null !== $this->tag) {
            $criteria['tags'] = [$this->tag];
        }

        return $criteria;
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        $shadowContainer = $this->getShadowContainer();
        $childOrderField = match ($shadowContainer->getChildrenOrder()) {
            'position' => 'node.position',
            'nodeName' => 'node.nodeName',
            'updatedAt' => 'node.updatedAt',
            'ns.publishedAt' => 'publishedAt',
            default => 'node.createdAt',
        };

        return [
            $childOrderField => $shadowContainer->getChildrenOrderDirection(),
        ];
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return 'admin/'.$this->getNamespace();
    }

    #[\Override]
    protected function setPublishedAt(PersistableInterface $item, ?\DateTimeInterface $dateTime): void
    {
        parent::setPublishedAt($item, $dateTime);

        if (!$item instanceof NodesSources) {
            return;
        }

        $this->denyAccessUnlessGranted(NodeVoter::EDIT_STATUS, $item->getNode());

        if (null !== $dateTime) {
            $dateTime = \DateTime::createFromInterface($dateTime);
        }

        $node = $item->getNode();
        $transition = match (true) {
            // Unpublishing a draft node only clears its publication date.
            null === $dateTime => $node->getStatus()->isDraft() ? null : 'reject',
            $dateTime <= new \DateTime() => 'publish',
            default => null,
        };
        /*
         * Applied before the date changes: a transition refused or not enabled (locked node, current status)
         * throws, and nothing of the item is written.
         */
        if (null !== $transition) {
            $warnings = $this->getNodeStatusTransitioner()->check($this->getActor(), $node, $transition)->warnings;
            $this->getNodeStatusTransitioner()->apply($this->getActor(), $node, $transition);
            foreach ($warnings as $warning) {
                $this->addFlash('warning', $warning);
            }
        }

        $item->setPublishedAt($dateTime);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return is_a($item, $this->getEntityClass());
    }

    /**
     * @param TEntity $item
     */
    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        return $item->getTitle() ?? $item->getNode()->getNodeName();
    }

    /**
     * @param TEntity $item
     *
     * @return Event[]
     */
    #[\Override]
    protected function createCreateEvent(PersistableInterface $item): array
    {
        return [
            new NodeCreatedEvent($item->getNode()),
            new NodesSourcesCreatedEvent($item),
        ];
    }

    /**
     * @param TEntity $item
     *
     * @return Event[]
     */
    #[\Override]
    protected function createUpdateEvent(PersistableInterface $item): array
    {
        return [
            new NodeUpdatedEvent($item->getNode()),
            new NodesSourcesUpdatedEvent($item),
        ];
    }

    /**
     * @param TEntity $item
     */
    protected function redirectToEditPage(PersistableInterface $item): RedirectResponse
    {
        return $this->redirectToRoute(
            'nodesEditSourcePage',
            ['nodeId' => $item->getNode()->getId(), 'translationId' => $item->getTranslation()->getId()],
        );
    }

    /**
     * @param TInputDto $input Input DTO returned by createInputDto method
     *
     * @return TEntity Returns a populated item from input DTO
     */
    protected function populateItem(object $input, Request $request): NodesSources
    {
        return $this->createEmptyItem($request);
    }

    #[\Override]
    public function addAction(Request $request): ?Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $nodeCreator = $this->container->get(NodeCreator::class);
        $creationInput = new NodeCreationInput(
            nodeType: $this->nodeTypes->get($this->getNodeTypeName()) ?? throw new \RuntimeException(sprintf('Node type %s is not defined.', $this->getNodeTypeName())),
            translation: $this->translationRepository->findDefault() ?? throw new \RuntimeException('No default translation found.'),
            parent: $this->getShadowContainer(),
        );
        // Votes now: items are created under the shadow container. Its violations are shown on submit.
        $nodeCreator->check($this->getActor(), $creationInput);

        $input = $this->createInputDto();
        $form = $this->createForm($this->getFormType(), $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /*
             * Creates and populates item from input DTO and request, then dispatches the creation events
             * once the item is flushed.
             */
            try {
                $item = $nodeCreator->create(
                    $this->getActor(),
                    $creationInput,
                    build: fn (): NodesSources => $this->populateItem($input, $request),
                    // @phpstan-ignore-next-line argument.type (the item built by populateItem() is a TEntity)
                    events: fn (NodesSources $item): mixed => $this->dispatchSingleOrMultipleEvent($this->createCreateEvent($item)),
                );

                $this->addFlash('confirm', $this->translator->trans(
                    '%namespace%.%item%.was_created',
                    [
                        '%item%' => $this->getEntityName($item),
                        '%namespace%' => $this->translator->trans($this->getNamespace()),
                    ]
                ));

                return $this->redirectToEditPage($item);
            } catch (ValidationFailedException $exception) {
                // A node-type not allowed under the shadow container.
                $this->addViolations($form, new CheckResult($exception->getViolations()));
            }
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $input;

        return $this->render(
            $this->getTemplateFolder().'/add.html.twig',
            $this->assignation,
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): RedirectResponse
    {
        /** @var TEntity|null $item */
        $item = $this->managerRegistry
            ->getRepository($this->getEntityClass())
            ->find($id);

        if (null === $item) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToEditPage($item);
    }

    /*
     * Each bulk-altered node is voted with NodeVoter::EDIT_STATUS or NodeVoter::DELETE: refuse users without
     * the matching role before the confirmation page.
     */
    #[\Override]
    public function bulkPublishAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES_STATUS');

        return parent::bulkPublishAction($request);
    }

    #[\Override]
    public function bulkUnpublishAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES_STATUS');

        return parent::bulkUnpublishAction($request);
    }

    #[\Override]
    public function bulkDeleteAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_NODES_DELETE');
        $this->additionalAssignation($request);

        return $this->bulkAction(
            $request,
            $this->getRequiredDeletionRole(),
            $this->createDeleteBulkForm(true),
            $this->createDeleteBulkForm(),
            fn (string $ids) => $this->createDeleteBulkForm(false, [
                'id' => $ids,
            ]),
            $this->getTemplateFolder().'/bulk_delete.html.twig',
            '%namespace%.%item%.was_deleted',
            /**
             * @param TEntity $item
             */
            function (NodesSources $item) {
                $this->denyAccessUnlessGranted(NodeVoter::DELETE, $item->getNode());
                $this->deleteNodesSources($item);
            },
            'bulkDeleteForm',
            // Do not trigger events, they are triggered in deleteNodesSources method
            fn (PersistableInterface $item) => [],
        );
    }

    /**
     * Delete node sources and possibly its node if it was the last source.
     */
    private function deleteNodesSources(NodesSources $data): void
    {
        $node = $data->getNode();

        if (1 === $node->getNodeSources()->count()) {
            // Dispatches NodeDeletedEvent once the node is deleted.
            $this->getNodeStatusTransitioner()->applyMany($this->getActor(), [$node], 'delete', true);
        } else {
            $this->eventDispatcher->dispatch(new NodesSourcesDeletedEvent($data));
            $this->removeItem($data);
        }
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): ?Response
    {
        throw new \LogicException('Use default node CRUD routes');
    }

    #[\Override]
    public static function getSubscribedServices(): array
    {
        return [
            ...parent::getSubscribedServices(),
            NodeStatusTransitioner::class => NodeStatusTransitioner::class,
            NodeDuplicatorService::class => NodeDuplicatorService::class,
            NodeCreator::class => NodeCreator::class,
        ];
    }

    private function getNodeStatusTransitioner(): NodeStatusTransitioner
    {
        return $this->container->get(NodeStatusTransitioner::class);
    }

    /**
     * The actor of the current request.
     */
    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }

    abstract protected function getShadowRootNodeName(): string;

    abstract protected function getNodeTypeName(): string;

    /**
     * @return class-string<TEntity>
     */
    #[\Override]
    abstract protected function getEntityClass(): string;

    /**
     * @return TInputDto
     */
    abstract protected function createInputDto(): object;
}
