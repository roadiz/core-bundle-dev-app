<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Setting\SettingGroupInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use RZ\Roadiz\RozierBundle\Form\SettingGroupType;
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
    use ManagedCrudTrait;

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

        return $this->handleCreation(
            $request,
            $this->createForm(SettingGroupType::class, $input, ['data_class' => SettingGroupInput::class]),
            $this->createEmptyItem($request),
            fn () => $this->settingManager->checkCreateGroup($this->getActor(), $input),
            fn () => $this->settingManager->createGroup($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $group = $this->findItem(SettingGroup::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $group);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($group);

        $input = SettingGroupInput::fromSettingGroup($group);

        return $this->handleEdition(
            $request,
            $this->createForm(SettingGroupType::class, $input, ['data_class' => SettingGroupInput::class]),
            $group,
            fn () => $this->settingManager->checkUpdateGroup($this->getActor(), $group, $input),
            fn () => $this->settingManager->updateGroup($this->getActor(), $group, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $group = $this->findItem(SettingGroup::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $group);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($group);
        $this->assignation['warnings'] = $this->settingManager->checkDeleteGroup($this->getActor(), $group)->warnings;

        return $this->handleDeletion(
            $request,
            $group,
            fn () => $this->settingManager->deleteGroup($this->getActor(), $group),
        );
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
}
