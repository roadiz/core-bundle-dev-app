<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use RZ\Roadiz\ApiBundle\Admin\Node\ReachablePages;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminLogRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Log entries of the LogListing (same rights and filters) grouped by record, author and day, the latest change first. The
 * record of a node or a node-source is the page of the node (ReachablePages) when the actor may read it, so that the
 * changes of its blocks are one group; else the node itself. Served by `GET /api/admin/activity`.
 *
 * @phpstan-type Activity array{id: int, day: string, userId: int|string|null, username: string|null, entityClass: string|null, entityId: string|null, entries: int, firstAt: string, lastAt: string, blocks: array<int, true>}
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class ActivityListing implements AdminFacetedListingInterface
{
    /** Period without `day` nor `loggedAt` filter, in days. */
    public const int DEFAULT_DAYS = 30;
    /** Longest accepted period, in days. */
    public const int MAX_DAYS = 366;
    /**
     * ponytail: the groups by entity are brought back to their page in PHP, hence bounded; grouping by page in the query
     * needs the page of each node to be stored.
     */
    public const int MAX_ROWS = 20000;

    private const array FACETS = ['day' => 'day', 'user' => 'userId'];

    public function __construct(
        private LogListing $logs,
        private AdminLogRepository $logRepository,
        private AdminNodeRepository $nodeRepository,
        private ReachablePages $reachablePages,
        private NodeUsageScope $scope,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Log::class;
    }

    #[\Override]
    public static function getOperation(): string
    {
        return 'activity';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Activity';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Log entries grouped by record (the page of a block), author and day, the latest change first.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return array_map(fn (AdminListingFilter $filter) => 'loggedAt' !== $filter->name ? $filter : new AdminListingFilter(
            'loggedAt',
            'dateRange',
            \sprintf('Date of the entries (bounds included), at most %d days. Default: the last %d days.', self::MAX_DAYS, self::DEFAULT_DAYS),
        ), $this->logs->getFilters());
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->logs->isGranted($actor);
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return \count($this->groups($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        $groups = $this->groups($actor, $filters);

        return [$this->describe($actor, \array_slice($groups, $offset, $limit)), \count($groups)];
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert(\is_array($item));

        return ['id' => $item['id'], 'label' => $item['label'] ?? mb_strimwidth($item['log']->getMessage(), 0, 120, '…'), 'labelLocale' => $item['labelLocale']];
    }

    #[\Override]
    public function getFacets(): array
    {
        return array_keys(self::FACETS);
    }

    #[\Override]
    public function facets(Actor $actor, array $filters, array $names): array
    {
        foreach ($names as $name) {
            if (!isset(self::FACETS[$name])) {
                throw new BadRequestHttpException(\sprintf('Unknown facet "%s", see /api/admin/listings.', $name));
            }
        }
        $groups = $this->groups($actor, $filters);
        $facets = [];
        foreach (array_unique($names) as $name) {
            $values = [];
            foreach ($groups as $group) {
                $value = $group[self::FACETS[$name]];
                $values[$value ?? ''] ??= ['value' => $value, 'count' => 0];
                ++$values[$value ?? '']['count'];
            }
            usort($values, fn (array $a, array $b) => [$b['count'], $a['value']] <=> [$a['count'], $b['value']]);
            $facets[$name] = ['values' => \array_slice($values, 0, self::MAX_FACET_VALUES), 'capped' => \count($values) > self::MAX_FACET_VALUES];
        }

        return $facets;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return list<Activity>
     */
    private function groups(Actor $actor, array $filters): array
    {
        $rows = $this->logRepository->countByEntityAuthorAndDay($this->logs->createQueryBuilder($actor, $this->bounded($filters)), self::MAX_ROWS + 1);
        if (\count($rows) > self::MAX_ROWS) {
            throw new UnprocessableEntityHttpException(\sprintf('More than %d records were changed: narrow the activity with "day", "loggedAt" or another filter.', self::MAX_ROWS));
        }

        // A node-source may be logged under its concrete class.
        $isSource = fn (array $row) => null !== $row['entityClass'] && is_a($row['entityClass'], NodesSources::class, true);
        $nodeOfSources = $this->nodeRepository->findNodeIdsOfSources(array_values(array_unique(array_map(
            fn (array $row) => (int) $row['entityId'],
            array_filter($rows, $isSource),
        ))));
        $nodes = [];
        foreach ($rows as $index => $row) {
            $node = match (true) {
                Node::class === $row['entityClass'] => (int) $row['entityId'],
                $isSource($row) => $nodeOfSources[(int) $row['entityId']] ?? null,
                default => null,
            };
            if (null !== $node) {
                $nodes[$index] = $node;
            }
        }
        $pages = $this->reachablePages->forNodes(array_values(array_unique($nodes)), $this->scope->nodeIds($actor));

        $groups = [];
        foreach ($rows as $index => $row) {
            $node = $nodes[$index] ?? null;
            $record = match (true) {
                null !== $node => [Node::class, (string) ($pages[$node] ?? $node)],
                // The node-source of a deleted node.
                $isSource($row) => [NodesSources::class, $row['entityId']],
                default => [$row['entityClass'], $row['entityId']],
            };
            // An author without id (external account) is known by its username; a renamed user is the same author.
            $key = serialize([$record, $row['day'], $row['userId'] ?? ['username' => $row['username']]]);
            $userId = $row['userId'];
            $groups[$key] ??= [
                'id' => $row['lastId'],
                'day' => $row['day'],
                'userId' => null !== $userId && ctype_digit($userId) ? (int) $userId : $userId,
                'username' => $row['username'],
                'entityClass' => $record[0],
                'entityId' => $record[1],
                'entries' => 0,
                'firstAt' => $row['firstAt'],
                'lastAt' => $row['lastAt'],
                'blocks' => [],
            ];
            $group = &$groups[$key];
            $group['entries'] += $row['entries'];
            $group['firstAt'] = min($group['firstAt'], $row['firstAt']);
            if ([$row['lastAt'], $row['lastId']] > [$group['lastAt'], $group['id']]) {
                [$group['lastAt'], $group['id'], $group['username']] = [$row['lastAt'], $row['lastId'], $row['username']];
            }
            if (null !== $node && (string) $node !== $record[1]) {
                $group['blocks'][$node] = true;
            }
            unset($group);
        }
        usort($groups, fn (array $a, array $b) => [$b['lastAt'], $b['id']] <=> [$a['lastAt'], $a['id']]);

        return $groups;
    }

    /**
     * The filters with a period of at most MAX_DAYS.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function bounded(array $filters): array
    {
        $period = LogListing::period($filters);
        $before = $period['before'] ?? new \DateTimeImmutable();
        $after = $period['after'] ?? $before->modify(\sprintf('-%d days', self::DEFAULT_DAYS));
        // Whole days: `before` may be the end of its day.
        if ($after < $before->modify(\sprintf('-%d days', self::MAX_DAYS))->setTime(0, 0)) {
            throw new BadRequestHttpException(\sprintf('The period of the activity is limited to %d days.', self::MAX_DAYS));
        }
        // An open end stays open: entries logged since are listed.
        $filters['loggedAt'] = array_map(fn (\DateTimeImmutable $date) => $date->format(\DateTimeInterface::ATOM), ['after' => $after] + $period);

        return $filters;
    }

    /**
     * Groups with their last entry and the label of their record: the title of a node the actor may read (default translation
     * first), else the title logged with the last entry.
     *
     * @param list<Activity> $groups
     *
     * @return list<array<string, mixed>>
     */
    private function describe(Actor $actor, array $groups): array
    {
        $logs = [];
        foreach ($this->logRepository->findBy(['id' => array_column($groups, 'id')]) as $log) {
            $logs[(int) $log->getId()] = $log;
        }
        $nodeIds = array_map(fn (array $group) => (int) $group['entityId'], array_filter($groups, fn (array $group) => Node::class === $group['entityClass']));
        $readable = $this->scope->nodeIds($actor);
        if (null !== $readable) {
            $nodeIds = array_intersect($nodeIds, $readable);
        }
        $labels = [];
        foreach ($this->nodeRepository->findSourcesOfNodes(array_values(array_unique($nodeIds)), null) as $source) {
            $nodeId = (int) $source->getNode()->getId();
            if (!isset($labels[$nodeId]) || $source->getTranslation()->isDefaultTranslation()) {
                $labels[$nodeId] = null !== $source->getTitle()
                    ? [$source->getTitle(), $source->getTranslation()->getLocale()]
                    : [$source->getNode()->getNodeName(), null];
            }
        }

        $items = [];
        foreach ($groups as $group) {
            $log = $logs[$group['id']] ?? null;
            if (null === $log) {
                // Purged since the entries were counted.
                continue;
            }
            $logged = $log->getAdditionalData()['entity_title'] ?? null;
            [$label, $locale] = (Node::class === $group['entityClass'] ? $labels[(int) $group['entityId']] ?? null : null)
                // The title of a block is not the one of its page.
                ?? [\is_string($logged) && [] === $group['blocks'] ? $logged : null, null];
            $items[] = ['blocks' => \count($group['blocks']), 'label' => $label, 'labelLocale' => $locale, 'log' => $log] + $group;
        }

        return $items;
    }
}
