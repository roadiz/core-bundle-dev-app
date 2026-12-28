<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminRealmRepository;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Realms (ROLE_ACCESS_REALMS, as RealmManagementVoter::READ of Core: no per-item restriction), sorted by id. Served
 * by `GET /api/admin/realms`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class RealmListing extends AbstractQueryBuilderListing
{
    private const array TYPES = [RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::TYPE_ROLE, RealmInterface::TYPE_USER];
    private const array BEHAVIOURS = [RealmInterface::BEHAVIOUR_NONE, RealmInterface::BEHAVIOUR_DENY, RealmInterface::BEHAVIOUR_HIDE_BLOCKS];

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminRealmRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Realm::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Realms';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Realms, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Names.'),
            new AdminListingFilter('type', 'enum', 'Realm type.', values: self::TYPES),
            new AdminListingFilter('behaviour', 'enum', 'Realm behaviour.', values: self::BEHAVIOURS),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminRealmRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_REALMS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Realm);

        return ['id' => (int) $item->getId(), 'label' => $item->getName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        foreach (['type' => self::TYPES, 'behaviour' => self::BEHAVIOURS] as $name => $values) {
            if (null === $value = AdminQueryFilters::string($query, $name)) {
                continue;
            }
            $filters[$name] = \in_array($value, $values, true)
                ? $value
                : throw new BadRequestHttpException(\sprintf('"%s" must be one of: %s.', $name, implode(', ', $values)));
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminRealmRepository::ORDER_FIELDS, 'Realms'));
    }
}
