<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Attribute;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Form\AttributeGroupType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Controller\ManagedCrudTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attribute groups are created, edited and deleted by AttributeManager, which votes and validates: forms are bound to
 * an AttributeGroupInput, never to the stored group.
 */
final class AttributeGroupController extends AbstractAdminController
{
    use ManagedCrudTrait;

    #[\Override]
    public static function getSubscribedServices(): array
    {
        return [
            ...parent::getSubscribedServices(),
            AttributeManager::class => AttributeManager::class,
        ];
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new AttributeGroupInput();

        return $this->handleCreation(
            $request,
            $this->createForm(AttributeGroupType::class, $input),
            $this->createEmptyItem($request),
            fn () => $this->attributeManager()->checkCreateGroup($this->getActor(), $input),
            fn () => $this->attributeManager()->createGroup($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $group = $this->findItem(AttributeGroup::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $group);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($group);

        $input = AttributeGroupInput::fromGroup($group);

        return $this->handleEdition(
            $request,
            $this->createForm(AttributeGroupType::class, $input),
            $group,
            fn () => $this->attributeManager()->checkUpdateGroup($this->getActor(), $group, $input),
            fn () => $this->attributeManager()->updateGroup($this->getActor(), $group, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $group = $this->findItem(AttributeGroup::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $group);
        $this->additionalAssignation($request);
        $this->assignation['warnings'] = $this->attributeManager()->checkDeleteGroup($this->getActor(), $group)->warnings;

        return $this->handleDeletion(
            $request,
            $group,
            fn () => $this->attributeManager()->deleteGroup($this->getActor(), $group),
        );
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof AttributeGroup;
    }

    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        // Edition and deletion share this check: vote the right of the requested action,
        // read from the controller method so that renamed routes keep the deletion attribute.
        $controller = $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_controller');
        $isDeletion = \is_string($controller) && str_ends_with($controller, '::deleteAction');
        $this->denyAccessUnlessGranted($isDeletion ? AttributeVoter::DELETE : AttributeVoter::EDIT, $item);
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'attribute_group';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new AttributeGroup();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/attributes/groups';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_ATTRIBUTES';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return AttributeGroup::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return AttributeGroupType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'attributeGroupsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'attributeGroupsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof AttributeGroup) {
            return $item->getName() ?? throw new \RuntimeException('AttributeGroup name is null');
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['canonicalName' => 'ASC'];
    }

    private function attributeManager(): AttributeManager
    {
        return $this->container->get(AttributeManager::class);
    }
}
