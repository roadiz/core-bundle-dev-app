<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminGroupRepository;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * User groups (ROLE_ACCESS_GROUPS, as GroupVoter::READ of Core: no per-item restriction, as the back-office list),
 * sorted by id. Served by `GET /api/admin/groups`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class GroupListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminGroupRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Group::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Groups';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'User groups, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Group names.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminGroupRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_GROUPS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Group);

        return ['id' => (int) $item->getId(), 'label' => $item->getName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminGroupRepository::ORDER_FIELDS, 'Groups'));
    }
}
