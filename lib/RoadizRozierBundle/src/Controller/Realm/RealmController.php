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
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use Symfony\Component\Form\Extension\Core\Type\FormType;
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
    use FormViolationsTrait;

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
        $form = $this->createForm(RealmType::class, $input);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->realmManager->checkCreate($this->getActor(), $input))
        ) {
            $realm = $this->realmManager->create($this->getActor(), $input);
            $this->addConfirmFlash('%namespace%.%item%.was_created', $realm);

            return $this->getPostSubmitResponse($realm, true, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $this->createEmptyItem($request);

        return $this->render($this->getTemplateFolder().'/add.html.twig', $this->assignation);
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $realm = $this->findRealm($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $realm);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($realm);

        $input = RealmInput::fromRealm($realm);
        $form = $this->createForm(RealmType::class, $input);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->realmManager->checkUpdate($this->getActor(), $realm, $input))
        ) {
            $this->realmManager->update($this->getActor(), $realm, $input);
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $realm);

            return $this->getPostSubmitResponse($realm, false, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $realm;

        return $this->render($this->getTemplateFolder().'/edit.html.twig', $this->assignation);
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $realm = $this->findRealm($id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $realm);
        $this->additionalAssignation($request);
        $check = $this->realmManager->checkDelete($this->getActor(), $realm);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->realmManager->delete($this->getActor(), $realm);
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $realm);

            return $this->getPostDeleteResponse($realm);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $realm;
        $this->assignation['warnings'] = $check->warnings;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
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

    private function findRealm(int|string $id): Realm
    {
        $realm = $this->getRepository()->find($id);
        if (!$realm instanceof Realm) {
            throw $this->createNotFoundException();
        }

        return $realm;
    }

    private function addConfirmFlash(string $message, Realm $realm): void
    {
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $this->getEntityName($realm),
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
