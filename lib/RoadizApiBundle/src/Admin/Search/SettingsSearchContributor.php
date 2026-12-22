<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Repository\AdminSettingRepository;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `settings` search group: settings whose name or description contains the searched text
 * (ROLE_ACCESS_SETTINGS, as SettingVoter::READ), as `{id, name, settingGroup}` (group name or
 * null), sorted by name. Values are neither searched nor returned.
 *
 * @internal
 */
final readonly class SettingsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminSettingRepository $settingRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'settings';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Settings';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_SETTINGS')) {
            return [[], 0];
        }

        [$settings, $total] = $this->settingRepository->search($query->search, $offset, $limit);

        return [array_map(fn (Setting $setting) => [
            'id' => $setting->getId(),
            'name' => $setting->getName(),
            'settingGroup' => $setting->getSettingGroup()?->getName(),
        ], $settings), $total];
    }
}
