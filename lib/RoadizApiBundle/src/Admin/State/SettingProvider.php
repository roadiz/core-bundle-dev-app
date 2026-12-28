<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSetting;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Repository\SettingRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/settings[/{id}]`: settings; the item is null (404) unless SettingVoter::READ is granted. Filters:
 * `search`, `group`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminSetting>
 *
 * @internal
 */
final readonly class SettingProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private SettingRepository $settingRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminSetting>|AdminSetting|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminSetting|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $setting = null !== $id ? $this->settingRepository->find($id) : null;

            return $setting instanceof Setting && $this->authorizationChecker->isGranted(SettingVoter::READ, $setting)
                ? AdminSetting::fromEntity($setting)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $setting): AdminSetting {
            \assert($setting instanceof Setting);

            return AdminSetting::fromEntity($setting);
        });
    }
}
