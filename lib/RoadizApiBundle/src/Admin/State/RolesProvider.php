<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRoles;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/roles`: every role of `security.role_hierarchy.roles` (parents and reachable roles), as the
 * back-office roles field reads them, with whether the token holds it and the roles it includes.
 *
 * @implements ProviderInterface<AdminRoles>
 *
 * @internal
 */
final readonly class RolesProvider implements ProviderInterface
{
    /**
     * @param array<string, list<string>> $roleHierarchy
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private array $roleHierarchy,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminRoles
    {
        $roles = array_unique([...array_keys($this->roleHierarchy), ...array_merge(...array_values($this->roleHierarchy))]);
        sort($roles);

        return new AdminRoles($this->adminAuthentication->getUser(), array_map(fn (string $role) => [
            'role' => $role,
            'assignable' => $this->authorizationChecker->isGranted($role),
            'includes' => $this->includedRoles($role),
        ], $roles));
    }

    /**
     * @return list<string>
     */
    private function includedRoles(string $role): array
    {
        $included = array_unique(array_diff($this->roleHierarchy[$role] ?? [], [$role]));
        sort($included);

        return $included;
    }
}
