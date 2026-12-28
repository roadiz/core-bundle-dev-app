<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroup;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroupMember;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * User groups:
 *
 * - `GET /api/admin/groups[/{id}]`: groups (GroupListing); the item is null (404) unless GroupVoter::READ is granted;
 * - `GET /api/admin/groups/{id}/users`: the members of the group (GroupMemberListing, its `group` filter taken from
 *   the path: 404 unless the group is readable, 403 unless GroupVoter::EDIT_USERS).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminGroup|AdminGroupMember>
 *
 * @internal
 */
final readonly class GroupProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private GroupRepository $groupRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminGroup>|TraversablePaginator<AdminGroupMember>|AdminGroup|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminGroup|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);

        if ($operation instanceof CollectionOperationInterface && AdminGroupMember::class === $operation->getClass()) {
            // The group of the path, whatever the query says: the listing votes on it (404, 403).
            $filters = \is_array($context['filters'] ?? null) ? $context['filters'] : [];
            $filters['group'] = null !== $id ? (string) $id : throw new NotFoundHttpException('Group not found.');

            return $this->collection->provide($operation, ['filters' => $filters] + $context, function (object|array $user): AdminGroupMember {
                \assert($user instanceof User);

                return AdminGroupMember::fromEntity($user);
            });
        }

        if ($operation instanceof CollectionOperationInterface) {
            return $this->collection->provide($operation, $context, function (object|array $group): AdminGroup {
                \assert($group instanceof Group);

                // ponytail: one count query per listed group; batch the page counts if groups grow numerous.
                return AdminGroup::fromEntity($group, $this->groupRepository->countMembers($group));
            });
        }

        $group = null !== $id ? $this->groupRepository->find($id) : null;

        return $group instanceof Group && $this->authorizationChecker->isGranted(GroupVoter::READ, $group)
            ? AdminGroup::fromEntity($group, $this->groupRepository->countMembers($group))
            : null;
    }
}
