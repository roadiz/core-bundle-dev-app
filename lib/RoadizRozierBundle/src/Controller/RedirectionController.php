<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionManager;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Form\RedirectionType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Redirections are created, changed and removed by RedirectionManager, which votes and validates them: forms are
 * bound to a RedirectionInput, never to the stored redirection.
 */
final class RedirectionController extends AbstractAdminWithBulkController
{
    use ManagedCrudTrait;

    public function __construct(
        private readonly RedirectionManager $redirectionManager,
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

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new RedirectionInput();

        return $this->handleCreation(
            $request,
            $this->createForm(RedirectionType::class, $input, ['data_class' => RedirectionInput::class]),
            $this->createEmptyItem($request),
            fn () => $this->redirectionManager->checkCreate($this->getActor(), $input),
            fn () => $this->redirectionManager->create($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $redirection = $this->findItem(Redirection::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $redirection);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($redirection);

        $input = RedirectionInput::fromRedirection($redirection);

        return $this->handleEdition(
            $request,
            $this->createForm(RedirectionType::class, $input, ['data_class' => RedirectionInput::class]),
            $redirection,
            fn () => $this->redirectionManager->checkUpdate($this->getActor(), $redirection, $input),
            fn () => $this->redirectionManager->update($this->getActor(), $redirection, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $redirection = $this->findItem(Redirection::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $redirection);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($redirection);

        return $this->handleDeletion(
            $request,
            $redirection,
            fn () => $this->redirectionManager->delete($this->getActor(), $redirection),
        );
    }

    /**
     * Bulk deletion removes each redirection with RedirectionManager, inside the transaction of the bulk action,
     * which dispatches the events.
     */
    #[\Override]
    protected function removeItem(PersistableInterface $item): void
    {
        if (!$item instanceof Redirection) {
            throw new \InvalidArgumentException('Item should be instance of '.Redirection::class);
        }
        $this->redirectionManager->delete($this->getActor(), $item);
    }

    /**
     * RedirectionManager logs each removal: bulk actions only show the message.
     */
    #[\Override]
    protected function publishBulkConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        $this->addFlash('confirm', $message);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof Redirection;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'redirection';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new Redirection();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/redirections';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_REDIRECTIONS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Redirection::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return RedirectionType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'redirectionsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'redirectionsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof Redirection) {
            return (string) $item->getQuery();
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['query' => 'ASC'];
    }

    #[\Override]
    protected function getBulkDeleteRouteName(): string
    {
        return 'redirectionsBulkDeletePage';
    }

    /**
     * Edition, deletion and bulk deletion share this check: RedirectionManager votes the requested action, before
     * any form is shown or any item of a bulk action is removed.
     */
    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        if (!$item instanceof Redirection) {
            throw new \InvalidArgumentException('Item should be instance of '.Redirection::class);
        }
        $route = $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route');
        if (\in_array($route, ['redirectionsDeletePage', $this->getBulkDeleteRouteName()], true)) {
            $this->redirectionManager->checkDelete($this->getActor(), $item);

            return;
        }
        $this->redirectionManager->checkUpdate($this->getActor(), $item, RedirectionInput::fromRedirection($item));
    }
}
