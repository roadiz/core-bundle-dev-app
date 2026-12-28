<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;

/**
 * `placements` usage group of a node: its placements as a shared block, the nodes (all statuses but deleted) of a
 * node-type declaring `sharedBlock` which reference it in the declared field, among the nodes the actor may read
 * (chroot) and the fields it may view, as `{node, nodeName, nodeType, title, status, visible, locales, field}` sorted by
 * node. They are in the `nodes` group too, among the other references.
 *
 * No group when no node-type declares `sharedBlock`, nor for a placement: it cannot be shared.
 *
 * @internal
 */
final readonly class SharedBlockPlacementsUsageContributor implements AdminUsageCounterInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
        private SharedBlockResolver $sharedBlockResolver,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        if (!$subject instanceof Node) {
            return false;
        }
        $fields = $this->sharedBlockResolver->getPlacementFields();

        return [] !== $fields && !isset($fields[$subject->getNodeTypeName()]);
    }

    #[\Override]
    public function getKey(): string
    {
        return 'placements';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Placements';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Node);
        $actor = $this->adminAuthentication->getActor();

        return $this->nodeRepository->findPlacements((int) $subject->getId(), $this->scope->nodeIds($actor), $this->scope->sharedBlockFieldNames($actor), $offset, $limit);
    }

    #[\Override]
    public function countMany(array $subjects): array
    {
        $actor = $this->adminAuthentication->getActor();
        $nodeIds = [];
        foreach ($subjects as $subject) {
            \assert($subject instanceof Node);
            $nodeIds[] = (int) $subject->getId();
        }

        return $this->nodeRepository->countPlacements($nodeIds, $this->scope->nodeIds($actor), $this->scope->sharedBlockFieldNames($actor));
    }
}
