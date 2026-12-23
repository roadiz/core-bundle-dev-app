<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminActivity;

/**
 * `GET /api/admin/activity`: the ActivityListing its operation declares (`roadiz_api.listing`).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminActivity>
 */
final readonly class AdminActivityProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminListingCollection $listingCollection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminActivity>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        return $this->listingCollection->provide($operation, $context, function (object|array $group): AdminActivity {
            \assert(\is_array($group));

            return new AdminActivity(
                $group['log'],
                $group['id'],
                $group['day'],
                $group['userId'],
                $group['username'],
                $group['entityClass'],
                $group['entityId'],
                $group['label'],
                $group['labelLocale'],
                $group['entries'],
                $group['blocks'],
                new \DateTimeImmutable($group['firstAt']),
                new \DateTimeImmutable($group['lastAt']),
                $group['log']->getMessage(),
            );
        });
    }
}
