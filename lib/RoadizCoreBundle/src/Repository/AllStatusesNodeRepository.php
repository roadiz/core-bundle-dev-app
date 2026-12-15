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
}
