<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Repository\AdminSettingRepository;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `setting_groups` search group: setting groups listed by `/api/admin/setting_groups?search=` (names;
 * ROLE_ACCESS_SETTINGS, as SettingVoter::READ), as `{id, name}`, sorted by name.
 *
 * @internal
 */
final readonly class SettingGroupsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminSettingRepository $settingRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'setting_groups';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Setting groups';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_SETTINGS')) {
            return [[], 0];
        }

        [$groups, $total] = $this->settingRepository->searchGroups($query->search, $offset, $limit);

        return [array_map(fn (SettingGroup $group) => [
            'id' => $group->getId(),
            'name' => $group->getName(),
        ], $groups), $total];
    }
}
