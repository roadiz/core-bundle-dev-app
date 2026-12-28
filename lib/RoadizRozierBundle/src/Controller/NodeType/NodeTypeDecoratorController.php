<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\NodeType;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorInput;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorManager;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeDecoratorVoter;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Controller\ManagedCrudTrait;
use RZ\Roadiz\RozierBundle\Form\NodeTypeDecoratorType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Decorators are created, changed and deleted by NodeTypeDecoratorManager, which votes and validates them: forms are
 * bound to a NodeTypeDecoratorInput, never to the stored decorator. The manager logs each change: the confirmation is
 * only shown.
 */
final class NodeTypeDecoratorController extends AbstractAdminController
{
    use ManagedCrudTrait;

    public function __construct(
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly NodeTypeDecoratorManager $decoratorManager,
        UrlGeneratorInterface $urlGenerator,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        TranslatorInterface $translator,
        LogTrail $logTrail,
        EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct($urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);
        $item = $this->createEmptyItem($request);
        \assert($item instanceof NodeTypeDecorator);
        $input = NodeTypeDecoratorInput::fromNodeTypeDecorator($item);
        $this->decoratorManager->checkCreate($this->getActor(), $input);

        return $this->handleCreation(
            $request,
            $this->createForm(NodeTypeDecoratorType::class, $input),
            $item,
            fn () => $this->decoratorManager->checkCreate($this->getActor(), $input),
            fn () => $this->decoratorManager->create($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $decorator = $this->findItem(NodeTypeDecorator::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $decorator);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($decorator);

        $input = NodeTypeDecoratorInput::fromNodeTypeDecorator($decorator);
        // The form needs the node-type: without it, the decorator can only be deleted.
        if (null === $this->nodeTypesBag->get(explode('.', $input->path)[0])) {
            throw $this->createNotFoundException('The node type of this decorator does not exist.');
        }

        return $this->handleEdition(
            $request,
            $this->createForm(NodeTypeDecoratorType::class, $input),
            $decorator,
            fn () => $this->decoratorManager->checkUpdate($this->getActor(), $decorator, $input),
            fn () => $this->decoratorManager->update($this->getActor(), $decorator, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $decorator = $this->findItem(NodeTypeDecorator::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $decorator);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($decorator);

        return $this->handleDeletion(
            $request,
            $decorator,
            fn () => $this->decoratorManager->delete($this->getActor(), $decorator),
        );
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof NodeTypeDecorator;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'node-types-decorators';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        $nodeTypeName = $request->get('nodeTypeName');
        $nodeTypeFieldName = $request->request->get('nodeTypeFieldName') ?? $request->query->get('nodeTypeFieldName');
        $nodeType = \is_string($nodeTypeName) && '' !== $nodeTypeName ? $this->nodeTypesBag->get($nodeTypeName) : null;

        if (null === $nodeType) {
            throw $this->createNotFoundException('A decorator needs an existing node type.');
        }

        $nodeTypeField = null;
        if ($nodeTypeFieldName && is_string($nodeTypeFieldName)) {
            $nodeTypeField = $this->nodeTypesBag->get($nodeTypeName)?->getFieldByName($nodeTypeFieldName);
        }
        if (null !== $nodeTypeField) {
            $property = NodeTypeDecoratorProperty::NODE_TYPE_FIELD_LABEL;
        } else {
            $property = NodeTypeDecoratorProperty::NODE_TYPE_DESCRIPTION;
        }

        return NodeTypeDecorator::withNodeType(
            $nodeType,
            $nodeTypeField,
            $property,
        );
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/node-types-decorators';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_NODETYPES';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return NodeTypeDecorator::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return NodeTypeDecoratorType::class;
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['path' => 'ASC'];
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'nodeTypeDecoratorsListPage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'nodeTypeDecoratorsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof NodeTypeDecorator) {
            return (string) $item;
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function additionalAssignation(Request $request): void
    {
        parent::additionalAssignation($request);

        $this->assignation['nodeTypes'] = $this->nodeTypesBag->all();

        $nodeTypeName = $request->get('nodeTypeName');
        if (!\is_string($nodeTypeName) || '' === $nodeTypeName) {
            return;
        }
        $nodeTypeFieldName = $request->request->get('nodeTypeFieldName') ?? $request->query->get('nodeTypeFieldName');
        $this->assignation['nodeType'] = $this->nodeTypesBag->get($nodeTypeName);
        if ($nodeTypeFieldName && is_string($nodeTypeFieldName)) {
            $this->assignation['nodeTypeField'] = $this->nodeTypesBag->get($nodeTypeName)?->getFieldByName($nodeTypeFieldName);
        }
    }

    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        // Edition and deletion share this check: vote the right of the requested action.
        $attribute = match ($this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route')) {
            'nodeTypeDecoratorsDeletePage' => NodeTypeDecoratorVoter::DELETE,
            default => NodeTypeDecoratorVoter::EDIT,
        };
        $this->denyAccessUnlessGranted($attribute, $item);
    }
}
