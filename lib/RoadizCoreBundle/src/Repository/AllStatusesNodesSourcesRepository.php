<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\LockMode;
use RZ\Roadiz\CoreBundle\Entity\Node;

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
}
