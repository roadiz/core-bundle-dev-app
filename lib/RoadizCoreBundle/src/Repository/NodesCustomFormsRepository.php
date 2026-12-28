<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<\RZ\Roadiz\CoreBundle\Entity\NodesCustomForms>
 */
final class NodesCustomFormsRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, NodesCustomForms::class, $dispatcher);
    }

    /**
     * Nodes referencing a custom form.
     */
    public function countNodesByCustomForm(CustomForm $customForm): int
    {
        $qb = $this->createQueryBuilder('ncf');

        return (int) $qb->select('COUNT(DISTINCT IDENTITY(ncf.node))')
            ->andWhere($qb->expr()->eq('ncf.customForm', ':customForm'))
            ->setParameter('customForm', $customForm)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getLatestPositionForFieldName(Node $node, string $fieldName): int
    {
        $query = $this->getEntityManager()->createQuery('
            SELECT MAX(ncf.position) FROM RZ\Roadiz\CoreBundle\Entity\NodesCustomForms ncf
            WHERE ncf.node = :node AND ncf.fieldName = :fieldName')
                    ->setParameter('node', $node)
                    ->setParameter('fieldName', $fieldName);

        $latestPosition = $query->getSingleScalarResult();

        return is_numeric($latestPosition) ? (int) $latestPosition : 0;
    }
}
