<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUser;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserChrootInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserGroupsInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserRolesInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\CoreBundle\User\UserManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `PUT /api/admin/users/{id}/{roles|groups|chroot}`, 200 with the user. See AdminDryRun.
 *
 * - `roles`: UserGroupManager::setUserRoles, which only gives or takes away roles the actor holds (422);
 * - `groups`: UserGroupManager::setUserGroups, GroupVoter::ASSIGN on each added or removed group (403); an unknown
 *   group is a 404;
 * - `chroot`: UserManager::updateChroot (superadmins only), a node the actor may read (else 404), never removed by a
 *   chrooted actor (422).
 *
 * Both services refuse to leave no active superadmin (422) and log the change.
 *
 * @implements ProcessorInterface<AdminUserRolesInput|AdminUserGroupsInput|AdminUserChrootInput, AdminUser|JsonResponse>
 *
 * @internal
 */
final readonly class UserAccessProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private UserGroupManager $userGroupManager,
        private UserManager $userManager,
        private GroupRepository $groupRepository,
        private AdminNodeReferences $nodeReferences,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminUser|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$previous instanceof AdminUser) {
            throw new \LogicException(\sprintf('Expected %s.', AdminUser::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $user = $previous->getEntity();

        if ($data instanceof AdminUserRolesInput) {
            /** @var list<string> $roles validated */
            $roles = $data->roles;

            return AdminDryRun::run(
                $context,
                fn () => $this->userGroupManager->checkSetUserRoles($actor, $user, $roles),
                fn () => AdminUser::fromEntity($this->userGroupManager->setUserRoles($actor, $user, $roles)),
            );
        }
        if ($data instanceof AdminUserGroupsInput) {
            $groups = array_map($this->group(...), array_values(array_unique($data->groups)));

            return AdminDryRun::run(
                $context,
                fn () => $this->userGroupManager->checkSetUserGroups($actor, $user, $groups),
                fn () => AdminUser::fromEntity($this->userGroupManager->setUserGroups($actor, $user, $groups)),
            );
        }
        if ($data instanceof AdminUserChrootInput) {
            $chroot = null !== $data->chroot ? $this->nodeReferences->get($data->chroot) : null;

            return AdminDryRun::run(
                $context,
                fn () => $this->userManager->checkUpdateChroot($actor, $user, $chroot),
                fn () => AdminUser::fromEntity($this->userManager->updateChroot($actor, $user, $chroot)),
            );
        }

        throw new \LogicException('Unexpected user access input.');
    }

    /**
     * @throws NotFoundHttpException when the group does not exist
     */
    private function group(mixed $id): Group
    {
        $group = \is_int($id) ? $this->groupRepository->find($id) : null;

        return $group instanceof Group ? $group : throw new NotFoundHttpException(\sprintf('Group %s not found.', \is_scalar($id) ? (string) $id : ''));
    }
}
