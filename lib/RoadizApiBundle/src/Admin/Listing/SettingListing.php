<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminSettingRepository;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Settings (ROLE_ACCESS_SETTINGS, as SettingVoter::READ of Core: no per-item restriction, hidden settings included),
 * sorted by id. Neither searched nor sorted by value. Served by `GET /api/admin/settings`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class SettingListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminSettingRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Setting::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Settings';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Settings, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Names and descriptions, never values.'),
            new AdminListingFilter('group', 'id', 'Setting group id.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminSettingRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_SETTINGS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Setting);

        return ['id' => (int) $item->getId(), 'label' => $item->getName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $group = AdminQueryFilters::string($query, 'group')) {
            $filters['group'] = AdminQueryFilters::id($group);
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminSettingRepository::ORDER_FIELDS, 'Settings'));
    }
}
