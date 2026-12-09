<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\User;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\GroupsType;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
/**
 * Groups of a user are changed by UserGroupManager, which votes GROUP_ASSIGN on each group added or removed.
 */
final class UserGroupController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly UserGroupManager $userGroupManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function editGroupsAction(Request $request, int $userId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->findUser($userId);
        $this->denyAccessUnlessGranted(UserVoter::EDIT_GROUPS, $user);

        $form = $this->buildEditGroupsForm($user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            if ($data['userId'] == $user->getId()) {
                if (array_key_exists('group', $data) && ($data['group'][0] ?? null) instanceof Group) {
                    $group = $data['group'][0];
                } elseif (array_key_exists('group', $data) && is_numeric($data['group'])) {
                    $group = $this->managerRegistry->getRepository(Group::class)->find($data['group']);
                } else {
                    $group = null;
                }

                if (null !== $group) {
                    /** @var list<Group> $groups */
                    $groups = array_values([...$user->getGroups()->toArray(), $group]);
                    if ($this->addViolations($form, $this->userGroupManager->checkSetUserGroups($actor, $user, $groups))) {
                        $this->userGroupManager->setUserGroups($actor, $user, $groups);
                        // UserGroupManager logs the change: the message is only shown.
                        $this->addFlash('confirm', $this->translator->trans('user.%user%.group.%group%.linked', [
                            '%user%' => $user->getUserName(),
                            '%group%' => $group->getName(),
                        ]));

                        /*
                         * Force redirect to avoid resending form when refreshing page
                         */
                        return $this->redirectToRoute('usersEditGroupsPage', ['userId' => $user->getId()]);
                    }
                }
            }
        }

        return $this->render('@RoadizRozier/users/groups.html.twig', [
            'user' => $user,
            'form' => $form->createView(),
        ]);
    }

    public function removeGroupAction(Request $request, int $userId, int $groupId, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_USERS');
        $user = $this->findUser($userId);
        $group = $this->managerRegistry->getRepository(Group::class)->find($groupId)
            ?? throw new ResourceNotFoundException();
        $groups = array_values(array_filter($user->getGroups()->toArray(), fn (Group $userGroup) => $userGroup->getId() !== $group->getId()));
        // Votes USER_EDIT_GROUPS and GROUP_ASSIGN before showing the page.
        $check = $this->userGroupManager->checkSetUserGroups($actor, $user, $groups);
        $this->denyAccessUnlessGranted(GroupVoter::ASSIGN, $group);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check)) {
            $this->userGroupManager->setUserGroups($actor, $user, $groups);
            $this->addFlash('confirm', $this->translator->trans('user.%user%.group.%group%.removed', [
                '%user%' => $user->getUserName(),
                '%group%' => $group->getName(),
            ]));

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute('usersEditGroupsPage', ['userId' => $user->getId()]);
        }

        return $this->render('@RoadizRozier/users/removeGroup.html.twig', [
            'user' => $user,
            'group' => $group,
            'form' => $form->createView(),
        ]);
    }

    private function findUser(int $userId): User
    {
        return $this->managerRegistry->getRepository(User::class)->find($userId)
            ?? throw new ResourceNotFoundException();
    }

    private function buildEditGroupsForm(User $user): FormInterface
    {
        $defaults = [
            'userId' => $user->getId(),
        ];
        $builder = $this->createFormBuilder($defaults)
            ->add(
                'userId',
                HiddenType::class,
                [
                    'data' => $user->getId(),
                    'constraints' => [
                        new NotNull(),
                        new NotBlank(),
                    ],
                ]
            )
            ->add(
                'group',
                GroupsType::class,
                [
                    'label' => 'Group',
                ]
            )
        ;

        return $builder->getForm();
    }
}
