<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\Query\Expr\Join;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;

final class AllStatusesNodeRepository extends NodeRepository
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
     * Ids of the nodes that are a user chroot or one of its ancestors: removing one of them would remove a chroot node.
     *
     * @return list<int>
     */
    public function findUserChrootAndAncestorIds(): array
    {
        /** @var list<Node> $chroots */
        $chroots = $this->createQueryBuilder('n')
            ->innerJoin(User::class, 'u', Join::WITH, 'u.chroot = n')
            ->getQuery()
            ->getResult();

        $ids = [];
        foreach ($chroots as $node) {
            for (; null !== $node; $node = $node->getParent()) {
                $ids[] = (int) $node->getId();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * One level of the node tree, whatever the node statuses: the children of the given nodes, or the root nodes.
     *
     * @param array<int|string>|null $parentIds null for the root nodes
     *
     * @return list<array{id: int, parentId: int|null, nodeTypeName: string}>
     */
    public function findTreeLevel(?array $parentIds): array
    {
        if (null !== $parentIds && [] === $parentIds) {
            return [];
        }
        $level = [];
        foreach (null === $parentIds ? [null] : array_chunk(array_values($parentIds), 1000) as $chunk) {
            $qb = $this->createQueryBuilder('n')
                ->select('n.id AS id', 'IDENTITY(n.parent) AS parentId', 'n.nodeTypeName AS nodeTypeName');
            if (null === $chunk) {
                $qb->andWhere($qb->expr()->isNull('n.parent'));
            } else {
                $qb->andWhere($qb->expr()->in('n.parent', ':parentIds'))->setParameter('parentIds', $chunk);
            }
            foreach ($qb->getQuery()->getScalarResult() as $row) {
                $level[] = [
                    'id' => (int) $row['id'],
                    'parentId' => null === $row['parentId'] ? null : (int) $row['parentId'],
                    'nodeTypeName' => (string) $row['nodeTypeName'],
                ];
            }
        }

        return $level;
    }
}
