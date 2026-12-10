<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * `nodes` usage group of a document: node-sources holding it in a document field, of the nodes
 * the actor may read (chroot), in the fields it may view.
 */
final readonly class DocumentNodesUsageContributor implements AdminUsageContributorInterface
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
        return $subject instanceof Document;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'nodes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-sources';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Document);

        return $this->nodeRepository->findDocumentUsage(
            (int) $subject->getId(),
            $this->scope->nodeIds($this->adminAuthentication->getActor()),
            $this->scope->viewableFieldNames($this->adminAuthentication->getActor(), FieldType::DOCUMENTS_T),
            $offset,
            $limit,
        );
    }
}
