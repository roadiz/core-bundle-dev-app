<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\LockMode;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

final class AllStatusesNodesSourcesRepository extends NodesSourcesRepository
{
    #[\Override]
    public function isDisplayingNotPublishedNodes(): bool
    {
        return true;
    }

    #[\Override]
    public function isDisplayingAllNodesStatuses(): bool
    {
        return true;
    }

    /**
     * Whether the node has a node-source in the default translation.
     */
    public function hasDefaultTranslationSource(Node $node): bool
    {
        $qb = $this->createQueryBuilder(self::NODESSOURCES_ALIAS);
        $qb->select($qb->expr()->count(self::NODESSOURCES_ALIAS.'.id'))
            ->innerJoin(self::NODESSOURCES_ALIAS.'.translation', 't')
            ->andWhere($qb->expr()->eq(self::NODESSOURCES_ALIAS.'.node', ':node'))
            ->andWhere($qb->expr()->eq('t.defaultTranslation', ':defaultTranslation'))
            ->setParameter('node', $node)
            ->setParameter('defaultTranslation', true);

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Number of node-sources of the node, in any translation.
     *
     * @param bool $forUpdate locks the counted rows until the current transaction ends, reading the latest
     *                        committed ones
     */
    public function countByNode(Node $node, bool $forUpdate = false): int
    {
        $qb = $this->createQueryBuilder(self::NODESSOURCES_ALIAS);
        $qb->select($qb->expr()->count(self::NODESSOURCES_ALIAS.'.id'))
            ->andWhere($qb->expr()->eq(self::NODESSOURCES_ALIAS.'.node', ':node'))
            ->setParameter('node', $node);
        $query = $qb->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return (int) $query->getSingleScalarResult();
    }

    /**
     * Node-sources of the published nodes among the given ones, in one translation, with their node and URL aliases.
     *
     * @param array<int> $nodeIds
     *
     * @return list<NodesSources>
     */
    public function findPublishedByNodeIdsAndTranslation(array $nodeIds, TranslationInterface $translation): array
    {
        if ([] === $nodeIds) {
            return [];
        }

        return $this->createQueryBuilder(self::NODESSOURCES_ALIAS)
            ->addSelect('n', 'ua')
            ->innerJoin(self::NODESSOURCES_ALIAS.'.node', 'n')
            ->leftJoin(self::NODESSOURCES_ALIAS.'.urlAliases', 'ua')
            ->andWhere('n.id IN (:nodeIds)')
            ->andWhere('n.status = :published')
            ->andWhere(self::NODESSOURCES_ALIAS.'.translation = :translation')
            ->orderBy('n.id')
            ->setParameter('nodeIds', array_values($nodeIds))
            ->setParameter('published', NodeStatus::PUBLISHED)
            ->setParameter('translation', $translation)
            ->getQuery()
            ->getResult();
    }
}
