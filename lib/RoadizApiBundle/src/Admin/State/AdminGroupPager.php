<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Grouped responses (usage, search): one group `{key, label, total, items, next}` per
 * contributor, at most `itemsPerPage` (default 50, 1 to 100) items per group. `next` links the
 * next page of a group (`?group={key}&page=`), which returns this group alone. An unknown group,
 * or a `page` without `group`, is a 400. A group whose contributor refuses a too large computation
 * (UnprocessableEntityHttpException) is `{key, label, total: null, items: [], next: null, error}`
 * among the other groups, and a 422 when requested alone (`?group=`).
 *
 * @internal
 */
final readonly class AdminGroupPager
{
    public const int ITEMS_PER_GROUP = 50;
    public const int MAX_ITEMS_PER_GROUP = 100;

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @template C of AdminGroupContributorInterface
     *
     * @param array<string, mixed>                                          $filters         query parameters
     * @param iterable<C>                                                   $contributors    contributors of the response
     * @param callable(C, int, int): array{list<array<string, mixed>>, int} $fetch           one page (offset, limit) of the
     *                                                                                       readable items of a group, and their total
     * @param array<string, mixed>                                          $routeParameters parameters of the `next` links (route of
     *                                                                                       the operation), besides group, page and itemsPerPage
     * @param string                                                        $kind            response kind, for error messages
     *
     * @return list<array{key: string, label: string, total: int|null, items: list<array<string, mixed>>, next: string|null, error?: string}>
     */
    public function groups(Operation $operation, array $filters, iterable $contributors, callable $fetch, array $routeParameters, string $kind): array
    {
        $group = AdminQueryFilters::string($filters, 'group');
        $limit = AdminQueryFilters::integer($filters, 'itemsPerPage', self::ITEMS_PER_GROUP, 1, self::MAX_ITEMS_PER_GROUP);
        $page = AdminQueryFilters::integer($filters, 'page', 1, 1, 999999);
        if (null === $group && isset($filters['page'])) {
            throw new BadRequestHttpException('"page" pages one group: add "group".');
        }

        $byKey = [];
        foreach ($contributors as $contributor) {
            if (isset($byKey[$contributor->getKey()])) {
                throw new \LogicException(\sprintf('Two %s contributors use the "%s" key.', $kind, $contributor->getKey()));
            }
            $byKey[$contributor->getKey()] = $contributor;
        }
        if (null !== $group) {
            if (!isset($byKey[$group])) {
                throw new BadRequestHttpException(\sprintf('Unknown %s group "%s": %s.', $kind, $group, implode(', ', array_keys($byKey))));
            }
            $byKey = [$group => $byKey[$group]];
        }

        $groups = [];
        foreach ($byKey as $key => $contributor) {
            try {
                [$items, $total] = $fetch($contributor, ($page - 1) * $limit, $limit);
            } catch (UnprocessableEntityHttpException $exception) {
                if (null !== $group) {
                    throw $exception;
                }
                // A group too large to compute does not fail the other groups of the list.
                $groups[] = ['key' => (string) $key, 'label' => $contributor->getLabel(), 'total' => null, 'items' => [], 'next' => null, 'error' => $exception->getMessage()];
                continue;
            }
            $groups[] = [
                'key' => (string) $key,
                'label' => $contributor->getLabel(),
                'total' => $total,
                'items' => $items,
                'next' => $page * $limit < $total
                    ? $this->urlGenerator->generate((string) $operation->getName(), array_filter([
                        ...$routeParameters,
                        'group' => $key,
                        'page' => $page + 1,
                        'itemsPerPage' => isset($filters['itemsPerPage']) ? $limit : null,
                    ], fn (mixed $value) => null !== $value))
                    : null,
            ];
        }

        return $groups;
    }
}
