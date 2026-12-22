<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeGroup;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Repository\AttributeGroupRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/attribute_groups[/{id}]`: attribute groups; the item is null (404) unless AttributeVoter::READ is
 * granted. Filters: `search`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminAttributeGroup>
 *
 * @internal
 */
final readonly class AttributeGroupProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AttributeGroupRepository $groupRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminAttributeGroup>|AdminAttributeGroup|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminAttributeGroup|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $group = null !== $id ? $this->groupRepository->find($id) : null;

            return $group instanceof AttributeGroup && $this->authorizationChecker->isGranted(AttributeVoter::READ, $group)
                ? AdminAttributeGroup::fromEntity($group)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $group): AdminAttributeGroup {
            \assert($group instanceof AttributeGroup);

            return AdminAttributeGroup::fromEntity($group);
        });
    }
}
