<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine;

use Doctrine\ORM\NoResultException;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;

final readonly class GlobalNodeSourceSearchHandler
{
    public function __construct(
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        private ?NodesSourcesRepository $nodesSourcesRepository = null,
    ) {
    }

    /**
     * Database results go through the same realm rules as NodesSourcesRepository::findBy(),
     * which the all-statuses repository used here does not apply.
     *
     * @param array<NodesSources> $nodesSources
     *
     * @return array<NodesSources>
     */
    private function filterByRealms(array $nodesSources): array
    {
        if (null === $this->nodesSourcesRepository || [] === $nodesSources) {
            return $nodesSources;
        }
        $readableIds = $this->nodesSourcesRepository->findIdsNotDeniedByRealms(
            array_map(fn (NodesSources $nodeSource) => (int) $nodeSource->getId(), $nodesSources)
        );

        return array_values(array_filter(
            $nodesSources,
            fn (NodesSources $nodeSource) => \in_array((int) $nodeSource->getId(), $readableIds, true)
        ));
    }

    private function getRepository(): NodesSourcesRepository
    {
        return $this->allStatusesNodesSourcesRepository;
    }

    /**
     * @return NodesSources[]
     */
    public function getNodeSourcesBySearchTerm(
        string $searchTerm,
        int $resultCount,
        ?Translation $translation = null,
    ): array {
        $safeSearchTerms = strip_tags($searchTerm);

        /**
         * First try with Solr.
         *
         * @var array<SolrSearchResultItem<NodesSources>> $nodesSources
         */
        $nodesSources = $this->getRepository()->findBySearchQuery(
            $safeSearchTerms,
            $resultCount
        );

        if (count($nodesSources) > 0) {
            return array_map(function (SolrSearchResultItem $item) {
                return $item->getItem();
            }, $nodesSources);
        }

        /*
         * Second try with sources fields
         */
        $nodesSources = $this->filterByRealms($this->getRepository()->searchBy(
            $safeSearchTerms,
            [],
            [],
            $resultCount
        ));

        if (0 === count($nodesSources)) {
            /*
             * Then try with node name.
             */
            $qb = $this->getRepository()->createQueryBuilder('ns');

            $qb->select('ns, n')
                ->innerJoin('ns.node', 'n')
                ->andWhere($qb->expr()->orX(
                    $qb->expr()->like('n.nodeName', ':nodeName'),
                    $qb->expr()->like('ns.title', ':nodeName')
                ))
                ->setMaxResults($resultCount)
                ->setParameter('nodeName', '%'.$safeSearchTerms.'%');

            if (null !== $translation) {
                $qb->andWhere($qb->expr()->eq('ns.translation', ':translation'))
                    ->setParameter('translation', $translation);
            }
            try {
                return $this->filterByRealms($qb->getQuery()->getResult());
            } catch (NoResultException $e) {
                return [];
            }
        }

        return $nodesSources;
    }
}
