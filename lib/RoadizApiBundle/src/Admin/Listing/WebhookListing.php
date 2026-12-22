<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminWebhookRepository;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Webhooks (ROLE_ACCESS_WEBHOOKS, as WebhookVoter::READ of Core: no per-item restriction), oldest first. Served by
 * `GET /api/admin/webhooks`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class WebhookListing extends AbstractQueryBuilderListing
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminWebhookRepository $repository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Webhook::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Webhooks';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Webhooks, oldest first.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Descriptions.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminWebhookRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_WEBHOOKS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Webhook);

        return ['id' => (string) $item->getId(), 'label' => (string) $item->getDescription()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminWebhookRepository::ORDER_FIELDS, 'Webhooks'));
    }
}
