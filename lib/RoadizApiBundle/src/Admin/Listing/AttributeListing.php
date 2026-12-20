<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttribute;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminAttributeRepository;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Attributes (ROLE_ACCESS_ATTRIBUTES is the only right AttributeVoter::READ of Core needs: no per-item restriction),
 * sorted by id. Served by `GET /api/admin/attributes`.
 *
 * @experimental the contract may still change
 */
final readonly class AttributeListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminAttributeRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Attribute::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Attributes';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Attributes, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Attribute codes and translated labels.'),
            new AdminListingFilter('group', 'id', 'Attribute group id.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminAttributeRepository::ORDER_FIELDS),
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
        \assert($item instanceof Attribute);

        return ['id' => (int) $item->getId(), 'label' => AdminAttribute::labelOf($item)];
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
        if (null !== $group = AdminQueryFilters::string($query, 'group')) {
            $filters['group'] = AdminQueryFilters::id($group);
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminAttributeRepository::ORDER_FIELDS, 'Attributes'));
    }
}
