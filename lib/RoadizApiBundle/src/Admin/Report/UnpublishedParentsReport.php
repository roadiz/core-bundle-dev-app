<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * `unpublished_parents` report: published readable nodes whose parent is not published. Only the
 * parent is checked: in a chain of unpublished ancestors, the topmost published node under an
 * unpublished one is listed. A parent outside the actor's chroot (or `under`) is not revealed.
 *
 * @internal
 */
final readonly class UnpublishedParentsReport implements AdminReportInterface, AdminListingInterface
{
    use AdminReportListingTrait;

    public function __construct(
        private NodeReportScope $scope,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): string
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
            .'by id: `node`, `nodeName`, `nodeType`, `title` (default translation), `status` and `parent` (`id`, `status`). Only the '
            .'parent is checked: the topmost published node under an unpublished one is listed.';
    }

    #[\Override]
    public function getParameters(): array
    {
        return NodeReportScope::PARAMETERS;
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->scope->isGranted($actor);
    }

    #[\Override]
    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        [$nodeIds, $nodeTypes] = $this->scope->resolve($actor, $filters);
        [$rows, $total] = $this->nodeRepository->findPublishedUnderUnpublishedParent($nodeIds, $nodeTypes, $offset, $limit);

        return [array_map(fn (array $row) => [
            'node' => $row['node'],
            'nodeName' => $row['nodeName'],
            'nodeType' => $row['nodeType'],
            'title' => $row['title'],
            'status' => $row['status'],
            'parent' => ['id' => $row['parent'], 'status' => $row['parentStatus']],
        ], $rows), $total];
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert(\is_array($item));

        return ['id' => $item['node'], 'label' => $item['title'] ?? $item['nodeName']];
    }
}
