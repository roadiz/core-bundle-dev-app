<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminSettingRepository;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Setting groups (ROLE_ACCESS_SETTINGS, as SettingVoter::READ of Core: no per-item restriction), sorted by id. Served
 * by `GET /api/admin/setting_groups`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class SettingGroupListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminSettingRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return SettingGroup::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Setting groups';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Setting groups, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Names.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminSettingRepository::GROUP_ORDER_FIELDS),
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
        \assert($item instanceof SettingGroup);

        return ['id' => (int) $item->getId(), 'label' => $item->getName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminGroupListQueryBuilder($filters, AdminQueryFilters::order($query, AdminSettingRepository::GROUP_ORDER_FIELDS, 'Setting groups'));
    }
}
