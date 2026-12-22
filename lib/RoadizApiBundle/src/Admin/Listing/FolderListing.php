<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Folders (ROLE_ACCESS_DOCUMENTS is the only right FolderVoter::READ of Core needs: no per-item restriction), sorted by
 * id. Served by `GET /api/admin/folders`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class FolderListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminFolderRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Folder::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Folders';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Folders, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Folders names and translated names.'),
            new AdminListingFilter('parent', 'id', 'Parent folder id.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminFolderRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Folder);

        return ['id' => (int) $item->getId(), 'label' => AdminFolder::nameOf($item)];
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

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminFolderRepository::ORDER_FIELDS, 'Folders'));
    }
}
