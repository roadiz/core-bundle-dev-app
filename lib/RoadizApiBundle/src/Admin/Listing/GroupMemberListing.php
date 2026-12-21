<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminGroupRepository;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Members of one group (required `group` filter: 404 unless GroupVoter::READ, 403 unless GroupVoter::EDIT_USERS, as
 * the back-office members page), sorted by username. Usernames only: the accounts are read from `/api/admin/users`,
 * voted again. Served by `GET /api/admin/groups/{id}/users`.
 *
 * @experimental the contract may still change
 */
final readonly class GroupMemberListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminGroupRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return User::class;
    }

    #[\Override]
    public static function getOperation(): string
    {
        return 'group_members';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Group members';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Members of a group, sorted by username.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('group', 'id', 'Group id.', required: true),
            new AdminListingFilter('search', 'string', 'Usernames.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminGroupRepository::MEMBER_ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_GROUPS');
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($actor, $filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof User);

        return ['id' => (int) $item->getId(), 'label' => $item->getUsername()];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $groupId = AdminQueryFilters::string($query, 'group') ?? throw new BadRequestHttpException('"group" is required.');
        $group = $this->repository->find(AdminQueryFilters::id($groupId));
        if (!$group instanceof Group || !$this->authorizationChecker->isGranted($actor, GroupVoter::READ, $group)) {
            throw new NotFoundHttpException('Group not found.');
        }
        if (!$this->authorizationChecker->isGranted($actor, GroupVoter::EDIT_USERS, $group)) {
            throw new AccessDeniedHttpException('Listing the members of this group requires every role it reaches.');
        }

        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminMemberListQueryBuilder($group, $filters, AdminQueryFilters::order($query, AdminGroupRepository::MEMBER_ORDER_FIELDS, 'Members'));
    }
}
