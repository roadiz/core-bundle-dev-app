<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;

/**
 * `nodes` usage group of a tag: nodes tagged with it (NodesTags), among the nodes the actor may
 * read (chroot), as `{node, nodeName, title}` sorted by node.
 *
 * @internal
 */
final readonly class NodesTagsDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return NodesTags::class;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'nodes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        return $this->nodeRepository->restrictNodeReferrers($qb, $alias, 'node', $this->scope->nodeIds($this->adminAuthentication->getActor()), null) ? $alias.'.id' : null;
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return $this->nodeRepository->describeNodeReferrers($qb, $alias, false, $offset, $limit);
    }
}
