<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;

/**
 * `unpublished_parents` report: published readable nodes whose parent is not published. Only the
 * parent is checked: in a chain of unpublished ancestors, the topmost published node under an
 * unpublished one is listed. A parent outside the actor's chroot (or `under`) is not revealed.
 */
final readonly class UnpublishedParentsReport implements AdminReportInterface
{
    public function __construct(
        private NodeReportScope $scope,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'unpublished_parents';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Published nodes under an unpublished parent';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Published readable nodes whose parent (readable too) is not published, deleted parents included, sorted '
            .'by id: `node`, `nodeType`, `title` (default translation), `status` and `parent` (`id`, `status`). Only the '
            .'parent is checked: the topmost published node under an unpublished one is listed.';
    }

    #[\Override]
    public function getParameters(): array
    {
        return NodeReportScope::PARAMETERS;
    }

    #[\Override]
    public function isGranted(): bool
    {
        return $this->scope->isGranted();
    }

    #[\Override]
    public function run(array $filters, int $offset, int $limit): array
    {
        [$nodeIds, $nodeTypes] = $this->scope->resolve($filters);
        [$rows, $total] = $this->nodeRepository->findPublishedUnderUnpublishedParent($nodeIds, $nodeTypes, $offset, $limit);

        return [array_map(fn (array $row) => [
            'node' => $row['node'],
            'nodeType' => $row['nodeType'],
            'title' => $row['title'],
            'status' => $row['status'],
            'parent' => ['id' => $row['parent'], 'status' => $row['parentStatus']],
        ], $rows), $total];
    }
}
