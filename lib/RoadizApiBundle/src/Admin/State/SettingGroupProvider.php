<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSettingGroup;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Repository\SettingGroupRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/setting_groups[/{id}]`: setting groups; the item is null (404) unless SettingVoter::READ is
 * granted. Filters: `search`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminSettingGroup>
 *
 * @internal
 */
final readonly class SettingGroupProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private SettingGroupRepository $groupRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminSettingGroup>|AdminSettingGroup|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminSettingGroup|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $group = null !== $id ? $this->groupRepository->find($id) : null;

            return $group instanceof SettingGroup && $this->authorizationChecker->isGranted(SettingVoter::READ, $group)
                ? AdminSettingGroup::fromEntity($group)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $group): AdminSettingGroup {
            \assert($group instanceof SettingGroup);

            return AdminSettingGroup::fromEntity($group);
        });
    }
}
