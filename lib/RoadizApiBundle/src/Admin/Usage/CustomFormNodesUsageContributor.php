<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * `nodes` usage group of a custom form: nodes holding it in a `custom-forms` field, among the
 * nodes the actor may read (chroot), in the fields it may view.
 */
final readonly class CustomFormNodesUsageContributor implements AdminUsageContributorInterface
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
        return $subject instanceof CustomForm;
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
        \assert($subject instanceof CustomForm);

        return $this->nodeRepository->findCustomFormUsage(
            (int) $subject->getId(),
            $this->scope->nodeIds($this->adminAuthentication->getActor()),
            $this->scope->viewableFieldNames($this->adminAuthentication->getActor(), FieldType::CUSTOM_FORMS_T),
            $offset,
            $limit,
        );
    }
}
