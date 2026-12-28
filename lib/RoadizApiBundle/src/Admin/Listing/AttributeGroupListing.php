<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeGroup;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminAttributeRepository;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Attribute groups (ROLE_ACCESS_ATTRIBUTES, as AttributeVoter::READ of Core: no per-item restriction), sorted by id.
 * Served by `GET /api/admin/attribute_groups`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class AttributeGroupListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminAttributeRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return AttributeGroup::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Attribute groups';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Attribute groups, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Canonical names and translated names.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminAttributeRepository::GROUP_ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_ATTRIBUTES');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof AttributeGroup);

        return ['id' => (int) $item->getId(), 'label' => AdminAttributeGroup::nameOf($item), 'labelLocale' => AdminAttributeGroup::nameLocaleOf($item)];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminGroupListQueryBuilder($filters, AdminQueryFilters::order($query, AdminAttributeRepository::GROUP_ORDER_FIELDS, 'Attribute groups'));
    }
}
