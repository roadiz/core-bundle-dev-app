<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroup;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroupInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroupRolesInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\GroupInput;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Group writes through UserGroupManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/groups`: create, 201 with the group;
 * - `PATCH /api/admin/groups/{id}`: a merge-patch of `name` (AdminMergePatch), 200 with the group;
 * - `DELETE /api/admin/groups/{id}`: delete, its members lose its roles, 204;
 * - `PUT /api/admin/groups/{id}/roles` `{roles}`: replace its roles, 200 with the group;
 * - `POST`, `DELETE /api/admin/groups/{id}/users/{userId}`: add a member (200 with the group) or remove one (204).
 *   A user the actor may neither view nor change the groups of is a 404, as an unknown one.
 *
 * @implements ProcessorInterface<AdminGroupInput|AdminGroupRolesInput|AdminGroup, AdminGroup|JsonResponse|null>
 *
 * @internal
 */
final readonly class GroupProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private UserGroupManager $groupManager,
        private GroupRepository $groupRepository,
        private UserRepository $userRepository,
        private AdminMergePatch $mergePatch,
        private ActorAuthorizationChecker $authorizationChecker,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminGroup|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminGroupInput) {
            $input = new GroupInput($data->name);

            return AdminDryRun::run(
                $context,
                fn () => $this->groupManager->checkCreateGroup($actor, $input),
                fn () => $this->toResource($this->groupManager->createGroup($actor, $input)),
            );
        }
        if ($data instanceof AdminGroupRolesInput) {
            $group = $this->previousGroup($context);
            $roles = array_values($data->roles);
            foreach ($roles as $index => $role) {
                if (!\is_string($role)) {
                    throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('This value should be of type string.', null, [], $data, \sprintf('roles[%d]', $index), $role)]));
                }
            }

            return AdminDryRun::run(
                $context,
                fn () => $this->groupManager->checkSetGroupRoles($actor, $group, $roles),
                fn () => $this->toResource($this->groupManager->setGroupRoles($actor, $group, $roles)),
            );
        }
        if (!$data instanceof AdminGroup) {
            throw new \LogicException(\sprintf('Expected %s, %s or %s.', AdminGroupInput::class, AdminGroupRolesInput::class, AdminGroup::class));
        }
        $group = $data->getEntity();
        $request = $context['request'] ?? null;
        $userId = $request instanceof Request ? $request->attributes->get('userId') : null;
        if (null !== $userId) {
            $user = $this->userRepository->find(AdminQueryFilters::itemId($userId) ?? 0);
            // An out of reach user is only told (403) to an actor who may view it.
            if (
                !$user instanceof User
                || (!$this->authorizationChecker->isGranted($actor, UserVoter::EDIT_GROUPS, $user) && !$this->authorizationChecker->isGranted($actor, UserVoter::VIEW, $user))
            ) {
                throw new NotFoundHttpException('User not found.');
            }

            return $operation instanceof DeleteOperationInterface
                ? AdminDryRun::run(
                    $context,
                    fn () => $this->groupManager->checkRemoveMember($actor, $group, $user),
                    function () use ($actor, $group, $user): null {
                        $this->groupManager->removeMember($actor, $group, $user);

                        return null;
                    },
                )
                : AdminDryRun::run(
                    $context,
                    fn () => $this->groupManager->checkAddMember($actor, $group, $user),
                    function () use ($actor, $group, $user): AdminGroup {
                        $this->groupManager->addMember($actor, $group, $user);

                        return $this->toResource($group);
                    },
                );
        }
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->groupManager->checkDeleteGroup($actor, $group),
                function () use ($actor, $group): null {
                    $this->groupManager->deleteGroup($actor, $group);

                    return null;
                },
            );
        }
        $input = $this->mergePatch->apply(GroupInput::fromGroup($group), AdminMergePatch::body($context['request'] ?? null), ['name']);

        return AdminDryRun::run(
            $context,
            fn () => $this->groupManager->checkUpdateGroup($actor, $group, $input),
            fn () => $this->toResource($this->groupManager->updateGroup($actor, $group, $input)),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function previousGroup(array $context): Group
    {
        $previous = $context['previous_data'] ?? null;
        if (!$previous instanceof AdminGroup) {
            throw new \LogicException(\sprintf('Expected the %s of the path.', AdminGroup::class));
        }

        return $previous->getEntity();
    }

    private function toResource(Group $group): AdminGroup
    {
        return AdminGroup::fromEntity($group, $this->groupRepository->countMembers($group));
    }
}
