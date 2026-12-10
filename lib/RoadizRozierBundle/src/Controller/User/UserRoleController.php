<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\User;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\RolesType;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
/**
 * Specific roles of a user are changed by UserGroupManager, which only gives or takes away roles the actor holds.
 */
final class UserRoleController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly UserGroupManager $userGroupManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function editRolesAction(Request $request, int $userId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->findUser($userId);
        $this->denyAccessUnlessGranted(UserVoter::EDIT_ROLES, $user);

        $form = $this->buildEditRolesForm($user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string|null $role */
            $role = $form->get('role')->getData();
            $roles = array_values([...$user->getUserRoles(), $role]);
            if (!is_string($role)) {
                $form->get('role')->addError(new FormError('Role not found'));
            } elseif ($this->addViolations($form, $this->userGroupManager->checkSetUserRoles($actor, $user, $roles))) {
                $this->userGroupManager->setUserRoles($actor, $user, $roles);
                // UserGroupManager logs the change: the message is only shown.
                $this->addFlash('confirm', $this->translator->trans('user.%user%.role.%role%.linked', [
                    '%user%' => $user->getUserName(),
                    '%role%' => $role,
                ]));

                return $this->redirectToRoute('usersEditRolesPage', ['userId' => $user->getId()]);
            }
        }

        return $this->render('@RoadizRozier/users/roles.html.twig', [
            'user' => $user,
            'form' => $form->createView(),
        ]);
    }

    public function removeRoleAction(Request $request, int $userId, string $role, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->findUser($userId);
        $roles = array_values(array_filter($user->getUserRoles(), fn (string $userRole) => $userRole !== $role));
        // Votes USER_EDIT_ROLES before showing the page; a role the actor does not hold is refused on submit.
        $check = $this->userGroupManager->checkSetUserRoles($actor, $user, $roles);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $this->userGroupManager->setUserRoles($actor, $user, $roles);
            $this->addFlash('confirm', $this->translator->trans('user.%name%.role_removed', ['%name%' => $user->getUserName()]));

            return $this->redirectToRoute('usersEditRolesPage', ['userId' => $user->getId()]);
        }

        return $this->render('@RoadizRozier/users/removeRole.html.twig', [
            'user' => $user,
            'role' => $role,
            'form' => $form->createView(),
        ]);
    }

    private function findUser(int $userId): User
    {
        return $this->managerRegistry->getRepository(User::class)->find($userId)
            ?? throw new ResourceNotFoundException();
    }

    private function buildEditRolesForm(User $user): FormInterface
    {
        $builder = $this->createFormBuilder()
            ->add(
                'role',
                RolesType::class,
                [
                    'label' => 'choose.role',
                    'roles' => $user->getUserRoles(),
                ]
            )
        ;

        return $builder->getForm();
    }
}
