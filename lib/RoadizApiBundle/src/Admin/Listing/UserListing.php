<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;

/**
 * Users the actor may view, filtered in the query as UserVoter::VIEW: ROLE_ACCESS_USERS required, superadmins listed
 * to superadmins only, and a chrooted actor only lists the users chrooted inside its own chroot. Sorted by username,
 * as the back-office list. Served by `GET /api/admin/users`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class UserListing extends AbstractQueryBuilderListing implements AdminFacetedListingInterface
{
    use QueryBuilderFacetsTrait;

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminUserRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return User::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Users';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Users the current user may view, sorted by username.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Username, email, public, first or last name.'),
            new AdminListingFilter('enabled', 'boolean', 'Enabled or disabled accounts.'),
            new AdminListingFilter('group', 'id', 'Members of this group.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminUserRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_USERS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof User);

        return ['id' => (int) $item->getId(), 'label' => $item->getUsername()];
    }

    private function facetItem(): string
    {
        return 'u.id';
    }

    private function facetExpressions(): array
    {
        return [
            'enabled' => ['value' => 'u.enabled', 'cast' => boolval(...)],
            'group' => ['value' => 'fg.id', 'cast' => intval(...), 'join' => ['u.groups', 'fg']],
        ];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $enabled = AdminQueryFilters::boolean($query, 'enabled')) {
            $filters['enabled'] = $enabled;
        }
        if (null !== $group = AdminQueryFilters::string($query, 'group')) {
            $filters['group'] = AdminQueryFilters::id($group);
        }
        $superAdmin = $actor->isSystem() || $this->authorizationChecker->isGranted($actor, 'ROLE_SUPERADMIN');
        // ponytail: the user chroot column stands for the chroot resolver of the subject (UserVoter), as the users
        // search group does.
        $chroot = $superAdmin ? null : $this->chrootResolver->getChroot($actor->token?->getUser());
        $scope = null !== $chroot ? array_values(array_map(intval(...), $this->offspringResolver->getAllOffspringIds($chroot))) : null;

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminUserRepository::ORDER_FIELDS, 'Users'), $superAdmin, $scope);
    }
}
