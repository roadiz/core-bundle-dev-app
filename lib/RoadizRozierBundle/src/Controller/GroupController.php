<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\RolesType;
use RZ\Roadiz\CoreBundle\Form\UsersType;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\GroupInput;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\RozierBundle\Form\GroupType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Twig\Error\RuntimeError;

/**
 * Groups are created, renamed, deleted and given roles by UserGroupManager, which votes and validates: forms are bound
 * to a GroupInput or to the role to add, never to the stored group.
 */
final class GroupController extends AbstractAdminController
{
    use FormViolationsTrait;

    #[\Override]
    public static function getSubscribedServices(): array
    {
        return [
            ...parent::getSubscribedServices(),
            UserGroupManager::class => UserGroupManager::class,
        ];
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new GroupInput();
        $form = $this->createForm(GroupType::class, $input);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->groupManager()->checkCreateGroup($this->getActor(), $input))
        ) {
            $group = $this->groupManager()->createGroup($this->getActor(), $input);
            $this->addConfirmFlash('%namespace%.%item%.was_created', $group);

            return $this->getPostSubmitResponse($group, true, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = new Group();

        return $this->render($this->getTemplateFolder().'/add.html.twig', $this->assignation);
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $group = $this->findGroup($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $group);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($group);

        $input = GroupInput::fromGroup($group);
        $form = $this->createForm(GroupType::class, $input);
        $form->handleRequest($request);
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->groupManager()->checkUpdateGroup($this->getActor(), $group, $input))
        ) {
            $this->groupManager()->updateGroup($this->getActor(), $group, $input);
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
        $check = $this->groupManager()->checkDeleteGroup($this->getActor(), $group);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $this->groupManager()->deleteGroup($this->getActor(), $group);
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
        return $item instanceof Group;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'group';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new Group();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/groups';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_GROUPS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Group::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return GroupType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'groupsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'groupsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof Group) {
            return $item->getName();
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    #[\Override]
    protected function getRequiredDeletionRole(): string
    {
        // Voted with the group as subject.
        return GroupVoter::DELETE;
    }

    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        $this->denyAccessUnlessGranted(GroupVoter::EDIT, $item);
    }

    /**
     * Return an edition form for requested group.
     *
     * @throws RuntimeError
     */
    public function editRolesAction(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredRole());

        /** @var Group|null $item */
        $item = $this->em()->find($this->getEntityClass(), $id);

        if (!$item instanceof Group) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(GroupVoter::EDIT_ROLES, $item);

        $this->assignation['item'] = $item;
        $form = $this->buildEditRolesForm($item);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $role = $form->get('role')->getData();
            if (!is_string($role)) {
                $form->get('role')->addError(new FormError('Role not found'));
            } elseif ($this->setRoles($form, $item, array_values([...$item->getRoles(), $role]))) {
                $this->addFlash('confirm', $this->translator->trans('role.%role%.linked_group.%group%', [
                    '%group%' => $item->getName(),
                    '%role%' => $role,
                ]));

                return $this->redirectToRoute('groupsEditRolesPage', ['id' => $item->getId()]);
            }
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/groups/roles.html.twig', $this->assignation);
    }

    /**
     * @throws RuntimeError
     */
    public function removeRolesAction(Request $request, int $id, string $role): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredRole());

        /** @var Group|null $item */
        $item = $this->em()->find($this->getEntityClass(), $id);

        if (!$item instanceof Group) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(GroupVoter::EDIT_ROLES, $item);

        $this->assignation['item'] = $item;
        $this->assignation['role'] = $role;

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->setRoles($form, $item, array_values(array_filter($item->getRoles(), fn (string $existingRole) => $existingRole !== $role)))
        ) {
            $this->addFlash('confirm', $this->translator->trans('role.%role%.removed_from_group.%group%', [
                '%role%' => $role,
                '%group%' => $item->getName(),
            ]));

            return $this->redirectToRoute('groupsEditRolesPage', ['id' => $item->getId()]);
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/groups/removeRole.html.twig', $this->assignation);
    }

    public function editUsersAction(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredRole());

        /** @var Group|null $item */
        $item = $this->em()->find($this->getEntityClass(), $id);

        if (!$item instanceof Group) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(GroupVoter::EDIT_USERS, $item);

        $this->assignation['item'] = $item;
        $form = $this->buildEditUsersForm($item);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var User|null $user */
            $user = $this->em()->find(User::class, (int) $form->get('userId')->getData());

            if (null !== $user) {
                $this->denyAccessUnlessGranted(UserVoter::EDIT_GROUPS, $user);
                $user->addGroup($item);
                $this->em()->flush();
                $msg = $this->translator->trans('user.%user%.linked.group.%group%', [
                    '%group%' => $item->getName(),
                    '%user%' => $user->getUserName(),
                ]);
                $this->logTrail->publishConfirmMessage($request, $msg, $user);

                return $this->redirectToRoute(
                    'groupsEditUsersPage',
                    ['id' => $item->getId()]
                );
            }
            $form->get('userId')->addError(new FormError('User not found'));
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/groups/users.html.twig', $this->assignation);
    }

    /**
     * @throws RuntimeError
     */
    public function removeUsersAction(Request $request, int $id, int $userId): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredRole());

        /** @var Group|null $item */
        $item = $this->em()->find($this->getEntityClass(), $id);
        /** @var User|null $user */
        $user = $this->em()->find(User::class, $userId);

        if (!$item instanceof Group) {
            throw $this->createNotFoundException();
        }

        if (null === $user) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(GroupVoter::EDIT_USERS, $item);
        $this->denyAccessUnlessGranted(UserVoter::EDIT_GROUPS, $user);

        $this->assignation['item'] = $item;
        $this->assignation['user'] = $user;

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->removeGroup($item);
            $this->em()->flush();
            $msg = $this->translator->trans('user.%user%.removed_from_group.%group%', [
                '%user%' => $user->getUsername(),
                '%group%' => $item->getName(),
            ]);
            $this->logTrail->publishConfirmMessage($request, $msg, $user);

            return $this->redirectToRoute(
                'groupsEditUsersPage',
                [
                    'id' => $item->getId(),
                ]
            );
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/groups/removeUser.html.twig', $this->assignation);
    }

    /**
     * @param list<string> $roles
     *
     * @return bool whether the roles were saved
     */
    private function setRoles(FormInterface $form, Group $group, array $roles): bool
    {
        if (!$this->addViolations($form, $this->groupManager()->checkSetGroupRoles($this->getActor(), $group, $roles))) {
            return false;
        }
        $this->groupManager()->setGroupRoles($this->getActor(), $group, $roles);

        return true;
    }

    private function findGroup(int|string $id): Group
    {
        $group = $this->getRepository()->find($id);
        if (!$group instanceof Group) {
            throw $this->createNotFoundException();
        }

        return $group;
    }

    private function addConfirmFlash(string $message, Group $group): void
    {
        // UserGroupManager logs the change: the message is only shown.
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $group->getName(),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function groupManager(): UserGroupManager
    {
        return $this->container->get(UserGroupManager::class);
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }

    private function buildEditRolesForm(Group $group): FormInterface
    {
        $builder = $this->createFormBuilder()
            ->add(
                'role',
                RolesType::class,
                [
                    'label' => 'choose.role',
                    'roles' => $group->getRoles(),
                ]
            )
        ;

        return $builder->getForm();
    }

    private function buildEditUsersForm(Group $group): FormInterface
    {
        $builder = $this->createFormBuilder()
            ->add(
                'userId',
                UsersType::class,
                [
                    'label' => 'choose.user',
                    'constraints' => [
                        new NotNull(),
                        new NotBlank(),
                    ],
                    'users' => $group->getUsers(),
                ]
            )
        ;

        return $builder->getForm();
    }
}
