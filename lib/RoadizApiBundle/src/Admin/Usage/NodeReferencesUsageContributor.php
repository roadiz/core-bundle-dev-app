<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * `nodes` usage group of a node: nodes referencing it in a `nodes` field, among the nodes the
 * actor may read (chroot), in the fields it may view.
 */
final readonly class NodeReferencesUsageContributor implements AdminUsageContributorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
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
        return 'nodes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Node);

        return $this->nodeRepository->findNodeReferences(
            (int) $subject->getId(),
            $this->scope->nodeIds($this->adminAuthentication->getActor()),
            $this->scope->viewableFieldNames($this->adminAuthentication->getActor(), FieldType::NODES_T),
            $offset,
            $limit,
        );
    }
}
