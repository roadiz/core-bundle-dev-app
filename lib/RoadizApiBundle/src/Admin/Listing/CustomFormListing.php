<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormRepository;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Custom forms (ROLE_ACCESS_CUSTOMFORMS is the only right CustomFormVoter::READ of Core needs: no per-item
 * restriction), sorted by id. Served by `GET /api/admin/custom_forms`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class CustomFormListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomForm::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Custom forms';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Custom forms, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Custom form names and display names.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminCustomFormRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_CUSTOMFORMS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof CustomForm);

        return ['id' => (int) $item->getId(), 'label' => $item->getDisplayName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        return $this->repository->createAdminListQueryBuilder(
            AdminQueryFilters::string($query, 'search'),
            AdminQueryFilters::order($query, AdminCustomFormRepository::ORDER_FIELDS, 'Custom forms'),
        );
    }
}
