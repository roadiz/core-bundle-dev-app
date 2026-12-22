<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `node_types` search group: node-types whose name or display name contains the searched text
 * (ROLE_ACCESS_NODES, as `/api/admin/node_types`), as `{name, displayName, color}`, sorted by
 * name. Node-types are configuration, not rows: they are filtered and sliced in memory.
 *
 * @internal
 */
final readonly class NodeTypesSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private DecoratedNodeTypes $nodeTypes,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'node_types';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-types';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_NODES')) {
            return [[], 0];
        }

        $search = mb_strtolower($query->search);
        $matches = array_values(array_filter(
            $this->nodeTypes->allSorted(),
            fn (NodeType $nodeType) => str_contains(mb_strtolower($nodeType->getName()), $search)
                || str_contains(mb_strtolower($nodeType->getDisplayName()), $search),
        ));

        return [array_map(fn (NodeType $nodeType) => [
            'name' => $nodeType->getName(),
            'displayName' => $nodeType->getDisplayName(),
            'color' => $nodeType->getColor(),
        ], \array_slice($matches, $offset, $limit)), \count($matches)];
    }
}
