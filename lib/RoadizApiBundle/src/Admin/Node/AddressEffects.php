<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\EventSubscriber\NodeRedirectionSubscriber;
use RZ\Roadiz\CoreBundle\Repository\RedirectionRepository;
use RZ\Roadiz\CoreBundle\Routing\NodePathTree;
use RZ\Roadiz\CoreBundle\Routing\NodePathTreeLoader;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What a write changing the paths of a node (move, rename, URL alias…) does to addresses and redirections: the
 * `addressEffects` of the responses.
 *
 * preview() plans them for a dry run, with the rules of NodeRedirectionSubscriber and NodeMover::redirectAll(): only the
 * node itself is redirected, not its descendants. apply() runs the write and reads what it did in the database.
 *
 * The node must be readable by the actor: its descendants then are too (NodeVoter::READ, chroot included). The former
 * target of a redirection may be any node: it is null unless readable.
 *
 * @phpstan-type PathChanges array{parent?: int|null, nodeName?: string, visible?: bool, home?: bool, shadow?: bool, aliases?: array<int, list<string>>}
 * @phpstan-type Effects array{
 *     addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>,
 *     total: int,
 *     redirections: list<array{action: 'created'|'retargeted'|'removed', id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>
 * }
 * @phpstan-type RedirectionRow array{id: int|null, type: int, target: NodesSources|null}
 *
 * @internal
 */
final readonly class AddressEffects
{
    /** Addresses listed at most, the node first then its descendants level by level; `total` counts them all. */
    public const int MAX_ADDRESSES = 100;
    private const array NONE = ['addresses' => [], 'total' => 0, 'redirections' => []];

    public function __construct(
        private NodePathTreeLoader $treeLoader,
        private NodeAddresses $nodeAddresses,
        private AdminNodeRepository $nodeRepository,
        private RedirectionRepository $redirectionRepository,
        private NodeRedirectionSubscriber $redirectionSubscriber,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @param PathChanges $changes     what the write changes, see NodePathTree::with()
     * @param bool        $redirecting whether the write dispatches NodePathChangedEvent (URL alias writes do not)
     *
     * @return Effects
     */
    public function preview(Node $node, array $changes, bool $redirecting = true): array
    {
        if ([] === $changes) {
            return self::NONE;
        }
        [$before, $after] = $this->plan($node, $changes);
        $queries = $redirecting ? $this->paths($node, $before, $after) : [];
        $redirections = $this->redirections($queries);

        return [
            ...$this->addresses($node, $before, $after),
            'redirections' => $this->redirectionChanges($queries, $redirections, $this->planRedirections($node, $before, $after, $redirections)),
        ];
    }

    /**
     * @template T
     *
     * @param PathChanges   $changes what the write changes, see NodePathTree::with(); the effects are none without any
     * @param \Closure(): T $write
     *
     * @return array{T, Effects}
     */
    public function apply(Node $node, array $changes, \Closure $write): array
    {
        if ([] === $changes) {
            return [$write(), self::NONE];
        }
        [$before, $planned] = $this->plan($node, $changes);
        $queries = $this->paths($node, $before, $planned);
        $former = $this->redirections($queries);

        $result = $write();

        $after = $this->treeLoader->load([(int) $node->getId()], (int) $node->getId());

        return [$result, [
            ...$this->addresses($node, $before, $after),
            'redirections' => $this->redirectionChanges($queries, $former, $this->redirections($queries)),
        ]];
    }

    /**
     * @param PathChanges $changes
     *
     * @return array{NodePathTree, NodePathTree} the paths of the node and its descendants before and after the changes
     */
    private function plan(Node $node, array $changes): array
    {
        $id = (int) $node->getId();
        $before = $this->treeLoader->load(array_values(array_filter([$id, $changes['parent'] ?? null])), $id);

        return [$before, $before->with($id, $changes)];
    }

    /**
     * @return array{addresses: list<array{node: int, nodeSource: int, locale: string, before: string|null, after: string|null}>, total: int}
     */
    private function addresses(Node $node, NodePathTree $before, NodePathTree $after): array
    {
        $changed = [];
        $total = 0;
        foreach ($before->subtree((int) $node->getId()) as $id) {
            foreach (array_keys($before->nodes[$id]['aliases']) as $translationId) {
                if ($this->key($id, $translationId, $before) !== $this->key($id, $translationId, $after) && ++$total <= self::MAX_ADDRESSES) {
                    $changed[$id][$translationId] = true;
                }
            }
        }

        $addresses = array_fill_keys(array_keys($changed), []);
        foreach ($this->nodeRepository->findSourcesOfNodes(array_keys($changed), null) as $source) {
            $id = (int) $source->getNode()->getId();
            if (isset($changed[$id][NodePathTree::translationId($source)])) {
                $addresses[$id][] = [
                    'node' => $id,
                    'nodeSource' => (int) $source->getId(),
                    'locale' => $source->getTranslation()->getLocale(),
                    'before' => $this->nodeAddresses->isReachable($id, $before) ? $this->nodeAddresses->path($source, $before) : null,
                    'after' => $this->nodeAddresses->isReachable($id, $after) ? $this->nodeAddresses->path($source, $after) : null,
                ];
            }
        }

        return ['addresses' => array_merge(...array_values($addresses)), 'total' => $total];
    }

    /**
     * What tells two addresses of a node-source apart, without generating them.
     */
    private function key(int $nodeId, int $translationId, NodePathTree $tree): ?string
    {
        return match (true) {
            !$this->nodeAddresses->isReachable($nodeId, $tree) => null,
            $tree->isHome($nodeId) => '',
            default => $tree->path($nodeId, $translationId),
        };
    }

    /**
     * The paths of the node itself in these trees.
     *
     * @return list<string>
     */
    private function paths(Node $node, NodePathTree ...$trees): array
    {
        $paths = [];
        foreach ($trees as $tree) {
            foreach ($node->getNodeSources() as $source) {
                $paths[] = $this->nodeAddresses->path($source, $tree);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param list<string> $queries
     *
     * @return array<string, RedirectionRow> by query
     */
    private function redirections(array $queries): array
    {
        $rows = [];
        foreach ($this->redirectionRepository->findByQueries($queries) as $redirection) {
            $rows[$redirection->getQuery()] = [
                'id' => $redirection->getId(),
                'type' => $redirection->getType(),
                'target' => $redirection->getRedirectNodeSource(),
            ];
        }

        return $rows;
    }

    /**
     * The redirections NodeMover::redirectAll() would leave: each former path is redirected, and a redirection from a new
     * path is removed.
     *
     * @param array<string, RedirectionRow> $rows
     *
     * @return array<string, RedirectionRow>
     */
    private function planRedirections(Node $node, NodePathTree $before, NodePathTree $after, array $rows): array
    {
        $id = (int) $node->getId();
        if ($before->isHome($id) || $after->isHome($id) || !$this->redirectionSubscriber->isRedirecting($node)) {
            return $rows;
        }
        $planned = $rows;
        $removed = [];
        $last = null;
        foreach ($node->getNodeSources() as $source) {
            $previous = $this->nodeAddresses->path($source, $before);
            if ($previous === $last) {
                // NodeMover::getNodeSourcesUrls() refuses translations sharing a URL: nothing is redirected.
                return $rows;
            }
            $last = $previous;
            $new = $this->nodeAddresses->path($source, $after);
            if ('' === $previous || '/' === $previous || $previous === $new) {
                continue;
            }
            if (isset($rows[$new])) {
                $removed[$new] = true;
            }
            $planned[$previous] = ['id' => $rows[$previous]['id'] ?? null, 'type' => Response::HTTP_MOVED_PERMANENTLY, 'target' => $source];
        }

        return array_diff_key($planned, $removed);
    }

    /**
     * @param list<string>                  $queries
     * @param array<string, RedirectionRow> $before
     * @param array<string, RedirectionRow> $after
     *
     * @return list<array{action: 'created'|'retargeted'|'removed', id: int|null, query: string, type: int, nodeSource: int|null, previousNodeSource: int|null}>
     */
    private function redirectionChanges(array $queries, array $before, array $after): array
    {
        $changes = [];
        foreach ($queries as $query) {
            $from = $before[$query] ?? null;
            $to = $after[$query] ?? null;
            $row = $to ?? $from;
            if (null === $row || (null !== $from && null !== $to && $from['type'] === $to['type'] && $from['target']?->getId() === $to['target']?->getId())) {
                continue;
            }
            $changes[] = [
                'action' => match (null) {
                    $from => 'created',
                    $to => 'removed',
                    default => 'retargeted',
                },
                'id' => $row['id'],
                'query' => $query,
                'type' => $row['type'],
                'nodeSource' => $this->readableId($to['target'] ?? null),
                'previousNodeSource' => $this->readableId($from['target'] ?? null),
            ];
        }

        return $changes;
    }

    private function readableId(?NodesSources $source): ?int
    {
        return null !== $source && $this->authorizationChecker->isGranted(NodeVoter::READ, $source) ? (int) $source->getId() : null;
    }
}
