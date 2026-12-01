<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCapabilities;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * `GET /api/admin/capabilities`: subject-less attributes voted for the current token.
 *
 * @implements ProviderInterface<AdminCapabilities>
 */
final readonly class CapabilitiesProvider implements ProviderInterface
{
    /** Attribute => whether it grants a write. */
    private const array ATTRIBUTES = [
        NodeVoter::SEARCH => false,
        NodeVoter::READ_AT_ROOT => false,
        NodeVoter::CREATE_AT_ROOT => true,
    ];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminCapabilities
    {
        $user = $this->adminAuthentication->getUser();
        $readOnly = $this->adminAuthentication->isReadOnly();
        $attributes = [];
        foreach (self::ATTRIBUTES as $attribute => $write) {
            $attributes[$attribute] = !($write && $readOnly) && $this->authorizationChecker->isGranted($attribute);
        }

        return new AdminCapabilities(
            $user,
            RoadizApiBundle::API_VERSION,
            array_values($this->roleHierarchy->getReachableRoleNames($user->getRoles())),
            $attributes,
        );
    }
}
