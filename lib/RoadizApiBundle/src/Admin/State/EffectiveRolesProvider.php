<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminEffectiveRoles;
use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * `GET /api/admin/users/{id}/effective_roles` and `/api/admin/groups/{id}/effective_roles`: null (404) unless
 * UserVoter::VIEW or GroupVoter::READ is granted; those of a user are a 403 without ROLE_ACCESS_USERS nor
 * ROLE_ACCESS_GROUPS. The roles of a group of the user are only read with GroupVoter::READ.
 *
 * @implements ProviderInterface<AdminEffectiveRoles>
 *
 * @internal
 */
final readonly class EffectiveRolesProvider implements ProviderInterface
{
    public const string GROUP = 'admin_group_effective_roles_get';

    /**
     * @param array<string, list<string>> $roles roles directly included in each role
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminUserRepository $userRepository,
        private GroupRepository $groupRepository,
        private RoleHierarchyInterface $roleHierarchy,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private array $roles,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminEffectiveRoles
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        if (null === $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null)) {
            return null;
        }

        if (self::GROUP === $operation->getName()) {
            $group = $this->groupRepository->find($id);

            return $group instanceof Group && $this->authorizationChecker->isGranted(GroupVoter::READ, $group)
                ? new AdminEffectiveRoles($group, $id, true, $this->describe($group->getRoles(), [], $group->getRoles()))
                : null;
        }

        $user = $this->userRepository->find($id);

        if (!$user instanceof User || !$this->authorizationChecker->isGranted(UserVoter::VIEW, $user)) {
            return null;
        }
        // As /api/admin/roles: the role hierarchy is not shown to the other users, even on their own account.
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_USERS') && !$this->authorizationChecker->isGranted('ROLE_ACCESS_GROUPS')) {
            throw new AccessDeniedHttpException('Reading the effective roles requires ROLE_ACCESS_USERS or ROLE_ACCESS_GROUPS.');
        }

        return $this->ofUser($user, $id);
    }

    private function ofUser(User $user, int $id): AdminEffectiveRoles
    {
        $complete = true;
        $groups = [];
        foreach ($user->getGroups() as $group) {
            if (!$this->authorizationChecker->isGranted(GroupVoter::READ, $group)) {
                $complete = false;
                continue;
            }
            foreach ($group->getRoles() as $role) {
                $groups[$role][] = ['id' => (int) $group->getId(), 'name' => $group->getName()];
            }
        }

        // ROLE_DEFAULT: added to every user by User::getRoles().
        return new AdminEffectiveRoles($user, $id, $complete, $this->describe($user->getUserRoles(), $groups, [...$user->getUserRoles(), ...array_keys($groups), 'ROLE_DEFAULT']));
    }

    /**
     * @param array<string>                                     $direct
     * @param array<string, list<array{id: int, name: string}>> $groups groups by role
     * @param array<string>                                     $held   roles given, before the role hierarchy
     *
     * @return list<array{role: string, direct: bool, groups: list<array{id: int, name: string}>, includedIn: list<string>}>
     */
    private function describe(array $direct, array $groups, array $held): array
    {
        $reached = array_unique($this->roleHierarchy->getReachableRoleNames(array_values($held)));
        sort($reached);

        return array_map(function (string $role) use ($direct, $groups, $reached): array {
            $givenBy = $groups[$role] ?? [];
            usort($givenBy, fn (array $a, array $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

            return [
                'role' => $role,
                'direct' => \in_array($role, $direct, true),
                'groups' => $givenBy,
                'includedIn' => array_values(array_filter(
                    $reached,
                    fn (string $parent) => $parent !== $role && \in_array($role, $this->roles[$parent] ?? [], true),
                )),
            ];
        }, $reached);
    }
}
