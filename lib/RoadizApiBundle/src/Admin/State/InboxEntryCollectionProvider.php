<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use Doctrine\ORM\Tools\Pagination\Paginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInboxEntry;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Inbox entries of the current user only (filtered in the query), newest first. An entry its
 * producer no longer describes for the reader is left out of the page.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminInboxEntry>
 *
 * @internal
 */
final readonly class InboxEntryCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private InboxEntryRepository $inboxEntryRepository,
        private InboxManager $inboxManager,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminInboxEntry>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $filters = $context['filters'] ?? [];
        $types = AdminQueryFilters::strings($filters, 'type');
        $sourceId = AdminQueryFilters::string($filters, 'sourceId');
        if (null !== $sourceId && 1 !== \count($types ?? [])) {
            throw new BadRequestHttpException('"sourceId" needs a single "type".');
        }
        $priorities = AdminQueryFilters::strings($filters, 'priority');
        $queryBuilder = $this->inboxEntryRepository->createByUserQueryBuilder(
            $this->adminAuthentication->getUser(),
            $this->inboxManager->getDeclaredSources(),
            AdminQueryFilters::boolean($filters, 'archived') ?? false,
            AdminQueryFilters::boolean($filters, 'unread'),
            AdminQueryFilters::boolean($filters, 'resolved'),
            $types,
            null !== $priorities ? array_map(
                fn (string $priority) => InboxPriority::tryFrom($priority)
                    ?? throw new BadRequestHttpException(\sprintf('Unknown priority "%s": low, normal or high.', $priority)),
                $priorities,
            ) : null,
            $sourceId,
        );
        $actor = $this->adminAuthentication->getActor();

        // ponytail: hidden entries are dropped from their page but still counted in totalItems; filter in SQL
        // per producer if hidden entries become common.
        return $this->pagination->paginate(function (int $offset, int $limit) use ($queryBuilder, $actor): array {
            $paginator = new Paginator($queryBuilder->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);
            $items = [];
            /** @var InboxEntry $entry */
            foreach ($paginator as $entry) {
                $description = $this->inboxManager->describe($actor, $entry);
                if (null !== $description) {
                    $items[] = AdminInboxEntry::fromEntity($entry, $description);
                }
            }

            return [$items, \count($paginator)];
        }, $operation, $context);
    }
}
