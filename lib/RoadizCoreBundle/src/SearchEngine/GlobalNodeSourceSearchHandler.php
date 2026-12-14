<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;

/**
 * @package RZ\Roadiz\CoreBundle\SearchEngine
 */
class GlobalNodeSourceSearchHandler
{
    private ObjectManager $em;

    public function __construct(ObjectManager $em)
    {
        $this->em = $em;
    }

    /**
     * @return EntityRepository<NodesSources>
     */
    protected function getRepository(): EntityRepository
    {
        return $this->em->getRepository(NodesSources::class);
    }

    /**
     * Database results go through the same realm rules as API collections
     * (see NodesSourcesRepository::findIdsNotDeniedByRealms()).
     *
     * @param array<NodesSources> $nodesSources
     * @return array<NodesSources>
     */
    private function filterByRealms(array $nodesSources): array
    {
        $repository = $this->getRepository();
        if ([] === $nodesSources || !$repository instanceof NodesSourcesRepository) {
            return $nodesSources;
        }
        $readableIds = $repository->findIdsNotDeniedByRealms(
            array_map(fn (NodesSources $nodeSource) => (int) $nodeSource->getId(), $nodesSources)
        );

        return array_values(array_filter(
            $nodesSources,
            fn (NodesSources $nodeSource) => \in_array((int) $nodeSource->getId(), $readableIds, true)
        ));
    }

    /**
     * @param bool $displayNonPublishedNodes
     *
     * @return $this
     */
    public function setDisplayNonPublishedNodes(bool $displayNonPublishedNodes): self
    {
        $this->getRepository()->setDisplayingNotPublishedNodes($displayNonPublishedNodes);
        return $this;
    }

    /**
     * @param string $searchTerm
     * @param int $resultCount
     * @param Translation|null $translation
     * @param bool $ignoreRealms Return results gated by realms the current user is not granted (back-office only)
     * @return NodesSources[]
     */
    public function getNodeSourcesBySearchTerm(
        string $searchTerm,
        int $resultCount,
        ?Translation $translation = null,
        bool $ignoreRealms = false
    ): array {
        $safeSearchTerms = strip_tags($searchTerm);

        /**
         * First try with Solr.
         *
         * @var array<SolrSearchResultItem<NodesSources>> $nodesSources
         */
        $nodesSources = $this->getRepository()->findBySearchQuery(
            $safeSearchTerms,
            $resultCount,
            $ignoreRealms
        );

        if (count($nodesSources) > 0) {
            return array_map(function (SolrSearchResultItem $item) {
                return $item->getItem();
            }, $nodesSources);
        }

        /*
         * Second try with sources fields
         */
        $nodesSources = $this->getRepository()->searchBy(
            $safeSearchTerms,
            [],
            [],
            $resultCount
        );
        if (!$ignoreRealms) {
            $nodesSources = $this->filterByRealms($nodesSources);
        }

        if (count($nodesSources) === 0) {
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
                ->setParameter('nodeName', '%' . $safeSearchTerms . '%');

            if (null !== $translation) {
                $qb->andWhere($qb->expr()->eq('ns.translation', ':translation'))
                    ->setParameter('translation', $translation);
            }
            try {
                return $ignoreRealms ? $qb->getQuery()->getResult() : $this->filterByRealms($qb->getQuery()->getResult());
            } catch (NoResultException $e) {
                return [];
            }
        }

        return $nodesSources;
    }
}
