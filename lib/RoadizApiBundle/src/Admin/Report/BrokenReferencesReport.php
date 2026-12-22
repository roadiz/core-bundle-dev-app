<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * `broken_references` report: references of a `nodes` field (among the fields the actor may
 * view) to a deleted node, or to an unpublished node from a published one. Documents and custom
 * forms references cannot break (their rows are removed with the document or custom form);
 * provider and many-to-many fields are not checked. A target outside the actor's chroot (or
 * `under`) is neither listed nor counted: an unpublished node the actor may not read is opaque.
 *
 * @internal
 */
final readonly class BrokenReferencesReport implements AdminReportInterface
{
    public function __construct(
        private NodeReportScope $scope,
        private NodeUsageScope $usageScope,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'broken_references';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Broken node references';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'References of a nodes field of readable nodes (deleted excluded) to a deleted readable node, or to an '
            .'unpublished readable node from a published node, sorted by node, field and position: `node`, `nodeType`, '
            .'`title` (default translation), `status`, `field` and `target` (`id`, `status`).';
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
        $fields = $this->usageScope->viewableFieldNames($actor, FieldType::NODES_T);
        if (null !== $nodeTypes) {
            $fields = array_intersect_key($fields, array_flip($nodeTypes));
        }
        [$rows, $total] = $this->nodeRepository->findBrokenNodeReferences($nodeIds, $fields, $offset, $limit);

        return [array_map(fn (array $row) => [
            'node' => $row['node'],
            'nodeType' => $row['nodeType'],
            'title' => $row['title'],
            'status' => $row['status'],
            'field' => $row['field'],
            'target' => ['id' => $row['target'], 'status' => $row['targetStatus']],
        ], $rows), $total];
    }
}
