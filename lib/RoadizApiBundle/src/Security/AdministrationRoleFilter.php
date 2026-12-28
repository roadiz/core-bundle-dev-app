<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Roles of a personal token issued without administration (AdminTokenAttributesListener).
 *
 * @internal
 */
final readonly class AdministrationRoleFilter
{
    /**
     * @param list<string> $administrationRoles `roadiz_api.admin.administration_roles`
     */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        #[Autowire('%roadiz_api.admin.administration_roles%')]
        private array $administrationRoles,
    ) {
    }

    /**
     * The roles reachable from $roles that reach no administration role (an administration role reaches itself).
     *
     * The result is closed under the role hierarchy: every role a kept role reaches is kept too, so no voter or
     * service reading the token roles, with or without the role hierarchy, ever finds an administration role in it.
     *
     * @param array<string> $roles
     *
     * @return list<string>
     */
    public function withoutAdministration(array $roles): array
    {
        return array_values(array_filter(
            array_unique($this->roleHierarchy->getReachableRoleNames($roles)),
            fn (string $role) => [] === array_intersect($this->roleHierarchy->getReachableRoleNames([$role]), $this->administrationRoles),
        ));
    }
}
