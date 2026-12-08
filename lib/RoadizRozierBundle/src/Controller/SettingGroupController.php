<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Setting\SettingGroupInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use RZ\Roadiz\RozierBundle\Form\SettingGroupType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Setting groups are created, changed and deleted by SettingManager, which votes and validates them: forms are bound
 * to a SettingGroupInput, never to the stored setting group. SettingManager logs each change: the confirmation is
 * only shown.
 */
final class SettingGroupController extends AbstractAdminController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly SettingManager $settingManager,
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
        $input = new SettingGroupInput();
        $this->settingManager->checkCreateGroup($this->getActor(), $input);

        $form = $this->createForm(SettingGroupType::class, $input, ['data_class' => SettingGroupInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->settingManager->checkCreateGroup($this->getActor(), $input))
        ) {
            $group = $this->settingManager->createGroup($this->getActor(), $input);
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

        $input = SettingGroupInput::fromSettingGroup($group);
        $form = $this->createForm(SettingGroupType::class, $input, ['data_class' => SettingGroupInput::class]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->settingManager->checkUpdateGroup($this->getActor(), $group, $input))
        ) {
            $this->settingManager->updateGroup($this->getActor(), $group, $input);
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
        $this->denyAccessUnlessItemGranted($group);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->settingManager->deleteGroup($this->getActor(), $group);
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $group);

            return $this->getPostDeleteResponse($group);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $group;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof SettingGroup;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'settingGroup';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new SettingGroup();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/settingGroups';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_SETTINGS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return SettingGroup::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return SettingGroupType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'settingGroupsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'settingGroupsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof SettingGroup) {
            return $item->getName();
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['name' => 'ASC'];
    }

    /**
     * Edition and deletion share this check: SettingManager votes the requested action before any form is shown.
     */
    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        if (!$item instanceof SettingGroup) {
            throw new \InvalidArgumentException('Item should be instance of '.SettingGroup::class);
        }
        if ('settingGroupsDeletePage' === $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route')) {
            $this->settingManager->checkDeleteGroup($this->getActor(), $item);

            return;
        }
        $this->settingManager->checkUpdateGroup($this->getActor(), $item, SettingGroupInput::fromSettingGroup($item));
    }

    private function findGroup(int|string $id): SettingGroup
    {
        $group = $this->getRepository()->find($id);
        if (!$group instanceof SettingGroup) {
            throw $this->createNotFoundException();
        }

        return $group;
    }

    private function addConfirmFlash(string $message, SettingGroup $group): void
    {
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $this->getEntityName($group),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
