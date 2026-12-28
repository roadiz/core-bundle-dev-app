<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Realm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Form\RealmType;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use RZ\Roadiz\CoreBundle\Realm\RealmManager;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Controller\ManagedCrudTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Realms are created, changed and deleted by RealmManager, which votes and validates them: forms are bound to a
 * RealmInput, never to the stored realm, and never show its password. RealmManager logs each change: the
 * confirmation is only shown.
 */
final class RealmController extends AbstractAdminController
{
    use ManagedCrudTrait;

    public function __construct(
        private readonly RealmManager $realmManager,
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

        $input = new RealmInput();

        return $this->handleCreation(
            $request,
            $this->createForm(RealmType::class, $input),
            $this->createEmptyItem($request),
            fn () => $this->realmManager->checkCreate($this->getActor(), $input),
            fn () => $this->realmManager->create($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $realm = $this->findItem(Realm::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $realm);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($realm);

        $input = RealmInput::fromRealm($realm);

        return $this->handleEdition(
            $request,
            $this->createForm(RealmType::class, $input),
            $realm,
            fn () => $this->realmManager->checkUpdate($this->getActor(), $realm, $input),
            fn () => $this->realmManager->update($this->getActor(), $realm, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $realm = $this->findItem(Realm::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $realm);
        $this->additionalAssignation($request);
        $this->assignation['warnings'] = $this->realmManager->checkDelete($this->getActor(), $realm)->warnings;

        return $this->handleDeletion(
            $request,
            $realm,
            fn () => $this->realmManager->delete($this->getActor(), $realm),
        );
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof Realm;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'realms';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new Realm();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/realms';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_REALMS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Realm::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return RealmType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'realmsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'realmsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        return $item instanceof Realm ? $item->getName() : '';
    }

    /**
     * RealmManager votes the edition before any form is shown (the deletion is voted by checkDelete()).
     */
    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        if (!$item instanceof Realm) {
            throw new \InvalidArgumentException('Item should be instance of '.Realm::class);
        }
        $this->realmManager->checkUpdate($this->getActor(), $item, RealmInput::fromRealm($item));
    }
}
