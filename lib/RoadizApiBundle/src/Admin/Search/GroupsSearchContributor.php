<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Repository\AdminGroupRepository;
use RZ\Roadiz\CoreBundle\Entity\Group;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `groups` search group: user groups listed by `/api/admin/groups?search=` (names; ROLE_ACCESS_GROUPS, as
 * GroupVoter::READ), as `{id, name}`, sorted by name.
 *
 * @internal
 */
final readonly class GroupsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminGroupRepository $groupRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'groups';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Groups';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_GROUPS')) {
            return [[], 0];
        }

        [$groups, $total] = $this->groupRepository->search($query->search, $offset, $limit);

        return [array_map(fn (Group $group) => [
            'id' => $group->getId(),
            'name' => $group->getName(),
        ], $groups), $total];
    }
}
