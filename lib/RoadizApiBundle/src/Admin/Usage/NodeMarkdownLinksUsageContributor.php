<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Admin\Node\MarkdownInternalLinks;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `markdown_links` usage group of a node: node-sources whose Markdown fields link to it (internal
 * links as MarkdownInternalLinks resolves them, whatever the locale of the path), among the nodes
 * the actor may read (chroot, every status), in the fields it may view. One item per node-source
 * and field, sorted by node, node-source then field.
 *
 * Candidates are selected in SQL (a field holding a root-relative link and `/` followed by the node
 * name or one of its URL aliases at the end of a path segment: `)`, `.html`, `?`, `#`, a title, a
 * trailing `/)` or the end of a line), then their links are extracted and resolved in PHP: the
 * items are counted and sliced after the extraction.
 *
 * @internal
 */
final readonly class NodeMarkdownLinksUsageContributor implements AdminUsageCounterInterface
{
    // ponytail: every candidate node-source is parsed on each request; beyond this bound the usage is
    // a 422. Store extracted links if sites outgrow it.
    public const int MAX_SOURCES = 5000;

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private MarkdownInternalLinks $links,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Node;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'markdown_links';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Markdown links';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Node);
        $nodeId = (int) $subject->getId();
        $identifiers = array_values(array_unique(array_map(mb_strtolower(...), [$subject->getNodeName(), ...$this->nodeRepository->findNodeUrlAliases($nodeId)])));

        // A link pattern and an identifier ending a path segment (LIKE wildcards in an identifier only widen it).
        // Each ending also after a trailing slash (`/about/?ref=nav`); a space covers link titles.
        $endings = [')', '.html', '?', '#', ' ', '>', "\t", "\n", "\r"];
        $endings = [...$endings, ...array_map(fn (string $ending) => '/'.$ending, $endings)];
        $identifierPatterns = [];
        foreach ($identifiers as $identifier) {
            $escaped = '%/'.addcslashes($identifier, '%_\\');
            // At the end of the text: a reference definition.
            $identifierPatterns = [...$identifierPatterns, $escaped, $escaped.'/', ...array_map(fn (string $ending) => $escaped.$ending.'%', $endings)];
        }
        $sources = $this->nodeRepository->findSourcesWithMarkdownLinks(
            $this->scope->nodeIds($this->adminAuthentication->getActor()),
            $this->links->viewableFields($this->adminAuthentication->getActor()),
            [AdminNodeRepository::MARKDOWN_LINK_PATTERNS, $identifierPatterns],
            null,
            true,
            self::MAX_SOURCES + 1,
        );
        if (\count($sources) > self::MAX_SOURCES) {
            throw new UnprocessableEntityHttpException(\sprintf('More than %d node-sources may link to this node.', self::MAX_SOURCES));
        }

        $links = $this->links->extract(array_column($sources, 'values'));
        $targets = $this->links->resolve($links);
        $items = [];
        foreach ($links as $index => $sourceLinks) {
            $fields = [];
            foreach ($sourceLinks as [$name, , , $identifier]) {
                if ($nodeId === ($targets[$identifier]['node'] ?? null)) {
                    $fields[$name] = true;
                }
            }
            foreach (array_keys($fields) as $name) {
                $items[] = [
                    'node' => $sources[$index]['node'],
                    'locale' => $sources[$index]['locale'],
                    'title' => $sources[$index]['title'],
                    'field' => (string) $name,
                ];
            }
        }

        return [$limit > 0 ? \array_slice($items, $offset, $limit) : [], \count($items)];
    }

    /**
     * One pass over every node-source holding a root-relative link (no per-node identifier patterns),
     * counted by target node like getUsage(): one item per node-source and field.
     */
    #[\Override]
    public function countMany(array $subjects): array
    {
        $nodeIds = [];
        foreach ($subjects as $subject) {
            \assert($subject instanceof Node);
            $nodeIds[(int) $subject->getId()] = 0;
        }
        $sources = $this->nodeRepository->findSourcesWithMarkdownLinks(
            $this->scope->nodeIds($this->adminAuthentication->getActor()),
            $this->links->viewableFields($this->adminAuthentication->getActor()),
            [AdminNodeRepository::MARKDOWN_LINK_PATTERNS],
            null,
            true,
            self::MAX_SOURCES + 1,
        );
        if (\count($sources) > self::MAX_SOURCES) {
            throw new UnprocessableEntityHttpException(\sprintf('More than %d node-sources hold Markdown links.', self::MAX_SOURCES));
        }

        $links = $this->links->extract(array_column($sources, 'values'));
        $targets = $this->links->resolve($links);
        foreach ($links as $sourceLinks) {
            $counted = [];
            foreach ($sourceLinks as [$name, , , $identifier]) {
                $node = $targets[$identifier]['node'] ?? null;
                if (\is_int($node) && isset($nodeIds[$node]) && !isset($counted[$node][$name])) {
                    $counted[$node][$name] = true;
                    ++$nodeIds[$node];
                }
            }
        }

        return $nodeIds;
    }
}
