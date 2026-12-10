<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Tag;

/**
 * `nodes` usage group of a tag: nodes tagged with it, among the nodes the actor may read (chroot).
 */
final readonly class TagNodesUsageContributor implements AdminUsageContributorInterface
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
        return $subject instanceof Tag;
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
        \assert($subject instanceof Tag);

        return $this->nodeRepository->findTagUsage((int) $subject->getId(), $this->scope->nodeIds($this->adminAuthentication->getActor()), $offset, $limit);
    }
}
