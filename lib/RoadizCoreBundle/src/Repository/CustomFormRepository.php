<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<CustomForm>
 */
final class CustomFormRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, CustomForm::class, $dispatcher);
    }

    /**
     * The custom form with its fields and every translation, in one query, to render it in any translation.
     */
    public function findOneForRendering(int $id): ?CustomForm
    {
        return $this->getEntityManager()->createQuery('
            SELECT cf, t, tt, f, ft, ftt FROM RZ\Roadiz\CoreBundle\Entity\CustomForm cf
            LEFT JOIN cf.translations t
            LEFT JOIN t.translation tt
            LEFT JOIN cf.fields f
            LEFT JOIN f.translations ft
            LEFT JOIN ft.translation ftt
            WHERE cf.id = :id
            ORDER BY f.position ASC')
            ->setParameter('id', $id)
            ->getOneOrNullResult();
    }

    /**
     * @return CustomForm[]
     */
    public function findAllWithRetentionTime(): array
    {
        $qb = $this->createQueryBuilder('cf');

        return $qb->andWhere($qb->expr()->isNotNull('cf.retentionTime'))
            ->getQuery()
            ->getResult();
    }

    /**
     * @return CustomForm[]
     *
     * @deprecated Use findByNodeAndFieldName instead
     */
    public function findByNodeAndField(Node $node, NodeTypeFieldInterface $field): array
    {
        $query = $this->getEntityManager()->createQuery('
            SELECT cf FROM RZ\Roadiz\CoreBundle\Entity\CustomForm cf
            INNER JOIN cf.nodes ncf
            WHERE ncf.fieldName = :fieldName AND ncf.node = :node
            ORDER BY ncf.position ASC')
                        ->setParameter('fieldName', $field->getName())
                        ->setParameter('node', $node);

        return $query->getResult();
    }

    /**
     * @return CustomForm[]
     */
    public function findByNodeAndFieldName(Node $node, string $fieldName): array
    {
        $query = $this->getEntityManager()->createQuery('
            SELECT cf FROM RZ\Roadiz\CoreBundle\Entity\CustomForm cf
            INNER JOIN cf.nodes ncf
            WHERE ncf.fieldName = :fieldName AND ncf.node = :node
            ORDER BY ncf.position ASC')
                        ->setParameter('fieldName', $fieldName)
                        ->setParameter('node', $node);

        return $query->getResult();
    }
}
