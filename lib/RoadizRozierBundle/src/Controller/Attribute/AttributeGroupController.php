<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Attribute;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Form\AttributeGroupType;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attribute groups are created, edited and deleted by AttributeManager, which votes and validates: forms are bound to
 * an AttributeGroupInput, never to the stored group.
 */
final class AttributeGroupController extends AbstractAdminController
{
    use FormViolationsTrait;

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
        $form = $this->createForm(AttributeGroupType::class, $input);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->attributeManager()->checkCreateGroup($this->getActor(), $input))
        ) {
            $group = $this->attributeManager()->createGroup($this->getActor(), $input);
            $this->addConfirmFlash('%namespace%.%item%.was_created', $group);

            return $this->getPostSubmitResponse($group, true, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $this->createEmptyItem($request);

        return $this->render($this->getTemplateFolder().'/add.html.twig', $this->assignation);
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $group = $this->findGroup($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $group);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($group);

        $input = AttributeGroupInput::fromGroup($group);
        $form = $this->createForm(AttributeGroupType::class, $input);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->attributeManager()->checkUpdateGroup($this->getActor(), $group, $input))
        ) {
            $this->attributeManager()->updateGroup($this->getActor(), $group, $input);
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $group);

            return $this->getPostSubmitResponse($group, false, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $group;

        return $this->render($this->getTemplateFolder().'/edit.html.twig', $this->assignation);
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $group = $this->findGroup($id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $group);
        $this->additionalAssignation($request);
        $check = $this->attributeManager()->checkDeleteGroup($this->getActor(), $group);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->attributeManager()->deleteGroup($this->getActor(), $group);
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $group);

            return $this->getPostDeleteResponse($group);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $group;
        $this->assignation['warnings'] = $check->warnings;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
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

    private function findGroup(int|string $id): AttributeGroup
    {
        $group = $this->getRepository()->find($id);
        if (!$group instanceof AttributeGroup) {
            throw $this->createNotFoundException();
        }

        return $group;
    }

    private function addConfirmFlash(string $message, AttributeGroup $group): void
    {
        // AttributeManager logs the change: the message is only shown.
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $group->getName(),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function attributeManager(): AttributeManager
    {
        return $this->container->get(AttributeManager::class);
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
