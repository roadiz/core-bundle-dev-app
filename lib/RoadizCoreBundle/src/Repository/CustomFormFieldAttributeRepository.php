<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<CustomFormFieldAttribute>
 */
final class CustomFormFieldAttributeRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, CustomFormFieldAttribute::class, $dispatcher);
    }

    /**
     * Private documents attached to the answers of a custom form (public documents are kept on deletion).
     */
    public function countDocumentsByCustomForm(CustomForm $customForm): int
    {
        $qb = $this->createQueryBuilder('cffa');

        return (int) $qb->select('COUNT(DISTINCT d.id)')
            ->innerJoin('cffa.documents', 'd')
            ->innerJoin('cffa.customFormAnswer', 'cfa')
            ->andWhere($qb->expr()->eq('cfa.customForm', ':customForm'))
            ->andWhere($qb->expr()->eq('d.private', ':private'))
            ->setParameter('customForm', $customForm)
            ->setParameter('private', true)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
