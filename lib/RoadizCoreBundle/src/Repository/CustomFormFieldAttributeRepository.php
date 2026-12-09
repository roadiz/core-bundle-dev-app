<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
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

    /**
     * Answer values of a custom form field.
     */
    public function countByField(CustomFormField $field): int
    {
        $qb = $this->createQueryBuilder('cffa');

        return (int) $qb->select('COUNT(cffa.id)')
            ->andWhere($qb->expr()->eq('cffa.customFormField', ':field'))
            ->setParameter('field', $field)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Private documents attached to the answer values of a custom form field (deleted with it).
     */
    public function countDocumentsByField(CustomFormField $field): int
    {
        $qb = $this->createQueryBuilder('cffa');

        return (int) $qb->select('COUNT(DISTINCT d.id)')
            ->innerJoin('cffa.documents', 'd')
            ->andWhere($qb->expr()->eq('cffa.customFormField', ':field'))
            ->andWhere($qb->expr()->eq('d.private', ':private'))
            ->setParameter('field', $field)
            ->setParameter('private', true)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
