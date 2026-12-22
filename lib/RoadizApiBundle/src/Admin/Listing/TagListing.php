<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Tags (ROLE_ACCESS_TAGS is the only right TagVoter::READ of Core needs: no per-item restriction), sorted by
 * id. Served by `GET /api/admin/tags`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class TagListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminTagRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Tag::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Tags';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Tags, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Tags names and translated names.'),
            new AdminListingFilter('parent', 'id', 'Parent tag id.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminTagRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_TAGS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Tag);

        return ['id' => (int) $item->getId(), 'label' => AdminTag::nameOf($item)];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $parent = AdminQueryFilters::string($query, 'parent')) {
            $filters['parent'] = AdminQueryFilters::id($parent);
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminTagRepository::ORDER_FIELDS, 'Tags'));
    }
}
