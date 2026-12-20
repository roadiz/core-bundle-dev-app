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
 */
final readonly class AttributeGroupListing implements AdminListingInterface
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
    public static function getOperation(): ?string
    {
        return null;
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
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof AttributeGroup);

        return ['id' => (int) $item->getId(), 'label' => AdminAttributeGroup::nameOf($item)];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminGroupListQueryBuilder($filters, AdminQueryFilters::order($query, AdminAttributeRepository::GROUP_ORDER_FIELDS, 'Attribute groups'));
    }
}
