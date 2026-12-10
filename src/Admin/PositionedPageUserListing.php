<?php

declare(strict_types=1);

namespace App\Admin;

use App\Entity\PositionedPageUser;
use App\Repository\PositionedPageUserRepository;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingFilter;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingQuery;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Example of a project listing: users linked to pages, for user managers (no per-item right).
 */
final readonly class PositionedPageUserListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private PositionedPageUserRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return PositionedPageUser::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Page users';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Users linked to pages, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('user', 'id', 'User id.'),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_USERS');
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
        \assert($item instanceof PositionedPageUser);

        // The page title is left out: this listing does not filter by node chroot, so it must not expose node data.
        return [
            'id' => (int) $item->getId(),
            'label' => $item->getUser()?->getUsername() ?? '?',
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(array $query): QueryBuilder
    {
        $user = AdminQueryFilters::string($query, 'user');

        return $this->repository->createAdminListQueryBuilder(null !== $user ? AdminQueryFilters::id($user) : null);
    }
}
