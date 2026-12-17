<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Api\Breadcrumbs;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;

final readonly class NodesSourcesBreadcrumbsFactory implements BreadcrumbsFactoryInterface
{
    public function __construct(private NodesSourcesRepository $nodesSourcesRepository)
    {
    }

    /*
     * Loop over parents and create a Breadcrumbs object with only visible nodes.
     * Parents realms deny to the current user are left out, with the same rules as
     * the repository reads. Publication is not checked, as in previous versions.
     */
    public function create(?PersistableInterface $entity, bool $onlyVisible = true): ?BreadcrumbsInterface
    {
        if (!$entity instanceof NodesSources) {
            return null;
        }

        if (!$entity->isReachable()) {
            return null;
        }

        $parents = [];
        while (null !== $entity = $entity->getParent()) {
            if (
                null !== $entity->getNode()
                && (!$onlyVisible || $entity->getNode()->isVisible())
            ) {
                $parents[] = $entity;
            }
        }
        if ([] === $parents) {
            return new Breadcrumbs([]);
        }

        $readableIds = $this->nodesSourcesRepository->findIdsNotDeniedByRealms(
            array_filter(array_map(fn (NodesSources $parent) => $parent->getId(), $parents))
        );

        return new Breadcrumbs(array_values(array_reverse(array_filter(
            $parents,
            fn (NodesSources $parent) => \in_array($parent->getId(), $readableIds, true)
        ))));
    }
}
