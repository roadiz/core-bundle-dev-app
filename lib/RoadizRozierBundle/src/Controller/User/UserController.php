<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\User;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminWithBulkController;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\UserDetailsType;
use RZ\Roadiz\RozierBundle\Form\UserType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Users are deleted, enabled and disabled by UserManager, which votes and refuses to delete the account of the actor
 * or to leave no active superadmin.
 */
class UserController extends AbstractAdminWithBulkController
{
    use FormViolationsTrait;

    public function __construct(
        FormFactoryInterface $formFactory,
        UrlGeneratorInterface $urlGenerator,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        TranslatorInterface $translator,
        LogTrail $logTrail,
        EventDispatcherInterface $eventDispatcher,
        private readonly bool $useGravatar,
    ) {
        parent::__construct($formFactory, $urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof User;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'user';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): User
    {
        $user = new User();
        $user->sendCreationConfirmationEmail(true);
        // A chrooted user manager can only create users locked into its own chroot.
        if (!$this->isGranted('ROLE_SUPERADMIN')) {
            $user->setChroot($this->container->get(NodeChrootResolver::class)->getChroot($this->getUser()));
        }

        return $user;
    }

    #[\Override]
    public static function getSubscribedServices(): array
    {
        return [
            ...parent::getSubscribedServices(),
            NodeChrootResolver::class => NodeChrootResolver::class,
            UserManager::class => UserManager::class,
        ];
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): ?Response
    {
        $user = $this->getRepository()->find($id);
        if (!$user instanceof User) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $user);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($user);
        $check = $this->userManager()->checkDelete($this->getActor(), $user);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $this->userManager()->delete($this->getActor(), $user);
            // UserManager logs the deletion: the message is only shown.
            $this->addFlash('confirm', $this->translator->trans('%namespace%.%item%.was_deleted', [
                '%item%' => $user->getUsername(),
                '%namespace%' => $this->translator->trans($this->getNamespace()),
            ]));

            return $this->getPostDeleteResponse($user);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $user;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
    }

    #[\Override]
    public function bulkDeleteAction(Request $request): Response
    {
        return $this->refusingViolations(fn () => parent::bulkDeleteAction($request));
    }

    /**
     * Each user is deleted by UserManager inside the transaction of the bulk action: the last active superadmin or the
     * account of the actor rolls the whole bulk action back.
     */
    #[\Override]
    protected function removeItem(PersistableInterface $item): void
    {
        if (!$item instanceof User) {
            throw new \InvalidArgumentException('Item should be instance of '.User::class);
        }
        $this->userManager()->delete($this->getActor(), $item);
    }

    /**
     * UserManager logs each change: bulk actions only show the message.
     */
    #[\Override]
    protected function publishBulkConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        $this->addFlash('confirm', $message);
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/users';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_USERS';
    }

    #[\Override]
    protected function getRequiredEditionRole(): string
    {
        // Allow any backoffice user to access user edition before
        // checking if current editing item is the same as current user.
        return 'ROLE_BACKEND_USER';
    }

    #[\Override]
    protected function getRequiredDeletionRole(): string
    {
        return 'ROLE_ACCESS_USERS_DELETE';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return User::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return UserType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'usersHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'usersEditPage';
    }

    #[\Override]
    protected function getBulkDeleteRouteName(): ?string
    {
        return 'usersBulkDeletePage';
    }

    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        parent::denyAccessUnlessItemGranted($item);

        $this->denyAccessUnlessGranted(UserVoter::EDIT, $item);

        // Edition, deletion and bulk actions share this check: vote the right of the requested action.
        $attribute = match ($this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route')) {
            'usersDeletePage', $this->getBulkDeleteRouteName() => UserVoter::DELETE,
            $this->getBulkEnableRouteName(), $this->getBulkDisableRouteName() => UserVoter::EDIT_SECURITY,
            default => null,
        };
        if (null !== $attribute) {
            $this->denyAccessUnlessGranted($attribute, $item);
        }
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if (!$item instanceof User) {
            throw new \RuntimeException('Invalid item type.');
        }

        return $item->getUsername();
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return ['username' => 'ASC'];
    }

    #[\Override]
    protected function createUpdateEvent(PersistableInterface $item): array|Event|null
    {
        if (!$item instanceof User) {
            throw new \RuntimeException('Invalid item type.');
        }
        /*
         * If pictureUrl is empty, use default Gravatar image.
         */
        if ('' == $item->getPictureUrl() && $this->useGravatar) {
            $item->setPictureUrl($item->getGravatarUrl());
        }

        return parent::createUpdateEvent($item);
    }

    public function editDetailsAction(Request $request, int $id): Response
    {
        $this->additionalAssignation($request);

        /** @var object|null $item */
        $item = $this->em()->find($this->getEntityClass(), $id);
        if (!$item instanceof PersistableInterface) {
            throw $this->createNotFoundException();
        }

        $this->prepareWorkingItem($item);
        $this->denyAccessUnlessGranted(UserVoter::EDIT_DETAIL, $item);

        $form = $this->createForm(UserDetailsType::class, $item);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /*
             * Events are dispatched before entity manager is flushed
             * to be able to throw exceptions before it is persisted.
             */
            $event = $this->createUpdateEvent($item);
            $this->dispatchSingleOrMultipleEvent($event);
            $this->em()->flush();

            /*
             * Event that requires that EM is flushed
             */
            $postEvent = $this->createPostUpdateEvent($item);
            $this->dispatchSingleOrMultipleEvent($postEvent);

            $msg = $this->translator->trans(
                '%namespace%.%item%.was_updated',
                [
                    '%item%' => $this->getEntityName($item),
                    '%namespace%' => $this->translator->trans($this->getNamespace()),
                ]
            );
            $this->logTrail->publishConfirmMessage($request, $msg, $item);

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute(
                'usersEditDetailsPage',
                ['id' => $item->getId()]
            );
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $item;

        return $this->render(
            $this->getTemplateFolder().'/editDetails.html.twig',
            $this->assignation,
        );
    }

    #[\Override]
    protected function additionalAssignation(Request $request): void
    {
        parent::additionalAssignation($request);

        $bulkEnableForm = $this->createEnableBulkForm(true);
        $this->assignation['bulkEnableForm'] = $bulkEnableForm->createView();
        $this->assignation['hasBulkActions'] = true;

        $bulkDisableForm = $this->createDisableBulkForm(true);
        $this->assignation['bulkDisableForm'] = $bulkDisableForm->createView();
    }

    /*
     * User specific bulk actions
     */

    protected function createEnableBulkForm(bool $get = false, ?array $data = null): FormInterface
    {
        return $this->createBulkForm(
            $this->getBulkEnableRouteName(),
            'bulk-enable',
            $get,
            $data
        );
    }

    protected function createDisableBulkForm(bool $get = false, ?array $data = null): FormInterface
    {
        return $this->createBulkForm(
            $this->getBulkDisableRouteName(),
            'bulk-disable',
            $get,
            $data
        );
    }

    private function getBulkEnableRouteName(): string
    {
        return 'usersBulkEnablePage';
    }

    private function getBulkDisableRouteName(): string
    {
        return 'usersBulkDisablePage';
    }

    public function bulkEnableAction(Request $request): Response
    {
        return $this->bulkAction(
            $request,
            $this->getRequiredRole(),
            $this->createEnableBulkForm(true),
            $this->createEnableBulkForm(),
            fn (string $ids) => $this->createEnableBulkForm(false, [
                'id' => $ids,
            ]),
            $this->getTemplateFolder().'/bulk_enable.html.twig',
            '%namespace%.%item%.was_enabled',
            fn (PersistableInterface $item) => $this->setEnabled($item, true),
            'bulkEnableForm',
            // No update event: it would also change the picture of each user.
            fn () => null,
        );
    }

    public function bulkDisableAction(Request $request): Response
    {
        return $this->refusingViolations(fn () => $this->bulkAction(
            $request,
            $this->getRequiredRole(),
            $this->createDisableBulkForm(true),
            $this->createDisableBulkForm(),
            fn (string $ids) => $this->createDisableBulkForm(false, [
                'id' => $ids,
            ]),
            $this->getTemplateFolder().'/bulk_disable.html.twig',
            '%namespace%.%item%.was_disabled',
            fn (PersistableInterface $item) => $this->setEnabled($item, false),
            'bulkDisableForm',
            // No update event: it would also change the picture of each user.
            fn () => null,
        ));
    }

    private function setEnabled(PersistableInterface $item, bool $enabled): void
    {
        if (!$item instanceof User) {
            throw new \InvalidArgumentException('Item should be instance of '.User::class);
        }
        $input = UserSecurityInput::fromUser($item);
        $input->enabled = $enabled;
        $this->userManager()->updateSecurity($this->getActor(), $item, $input);
    }

    /**
     * A refused bulk action changed nothing: its violations are shown on the user list.
     *
     * @param \Closure(): Response $bulkAction
     */
    private function refusingViolations(\Closure $bulkAction): Response
    {
        try {
            return $bulkAction();
        } catch (ValidationFailedException $exception) {
            foreach ($exception->getViolations() as $violation) {
                $this->addFlash('error', (string) $violation->getMessage());
            }

            return $this->redirectToRoute($this->getDefaultRouteName(), $this->getDefaultRouteParameters());
        }
    }

    private function userManager(): UserManager
    {
        return $this->container->get(UserManager::class);
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
