<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Model\AttributableInterface;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<AttributeValue>
 */
final class AttributeValueRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, AttributeValue::class, $dispatcher);
    }

    /**
     * Locks the attribute value row until the end of the current transaction, serializing the writers of its
     * translations.
     */
    public function lockForUpdate(AttributeValue $attributeValue): void
    {
        $this->createQueryBuilder('av')
            ->select('av.id')
            ->andWhere('av.id = :id')
            ->setParameter('id', $attributeValue->getId())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /**
     * @return array{values: int, nodes: int} the values of the attribute, and the nodes holding them
     */
    public function countByAttribute(AttributeInterface $attribute): array
    {
        $qb = $this->createQueryBuilder('av');
        /** @var array{valueCount: int|string, nodeCount: int|string} $counts */
        $counts = $qb->select('COUNT(av.id) AS valueCount', 'COUNT(DISTINCT IDENTITY(av.node)) AS nodeCount')
            ->andWhere($qb->expr()->eq('av.attribute', ':attribute'))
            ->setParameter('attribute', $attribute)
            ->getQuery()
            ->getSingleResult();

        return ['values' => (int) $counts['valueCount'], 'nodes' => (int) $counts['nodeCount']];
    }

    /**
     * @return list<int> the ids of the nodes holding a value of the attribute
     */
    public function findNodeIdsByAttribute(AttributeInterface $attribute): array
    {
        $qb = $this->createQueryBuilder('av');
        $qb->select('DISTINCT IDENTITY(av.node)')
            ->andWhere($qb->expr()->eq('av.attribute', ':attribute'))
            ->setParameter('attribute', $attribute);

        return array_values(array_map(intval(...), $qb->getQuery()->getSingleColumnResult()));
    }

    /**
     * @return array<AttributeValue>
     */
    public function findByAttributable(
        AttributableInterface $attributable,
        bool $orderByWeight = false,
    ): array {
        $qb = $this->createQueryBuilder('av');
        $qb = $qb->addSelect('avt')
            ->addSelect('a')
            ->addSelect('at')
            ->addSelect('ad')
            ->addSelect('ag')
            ->addSelect('agt')
            // We need to fetch values without translations too
            ->leftJoin('av.attributeValueTranslations', 'avt')
            ->innerJoin('av.attribute', 'a')
            ->leftJoin('a.attributeDocuments', 'ad')
            ->leftJoin('a.attributeTranslations', 'at')
            ->leftJoin('a.group', 'ag')
            ->leftJoin('ag.attributeGroupTranslations', 'agt')
            ->andWhere($qb->expr()->eq('av.node', ':attributable'))
            ->setParameter('attributable', $attributable)
            ->setCacheable(true);

        if ($orderByWeight) {
            $qb->addOrderBy('a.weight', 'DESC');
        } else {
            $qb->addOrderBy('av.position', 'ASC');
        }

        return $qb->getQuery()
            ->getResult();
    }

    public function findByAttributableAndTranslation(
        AttributableInterface $attributable,
        TranslationInterface $translation,
    ): array {
        $qb = $this->createQueryBuilder('av');

        return $qb->addSelect('avt')
            ->addSelect('a')
            ->addSelect('at')
            ->addSelect('ad')
            ->addSelect('ag')
            ->addSelect('agt')
            ->innerJoin('av.attributeValueTranslations', 'avt')
            ->innerJoin('av.attribute', 'a')
            ->leftJoin('a.attributeTranslations', 'at')
            ->leftJoin('a.attributeDocuments', 'ad')
            ->leftJoin('a.group', 'ag')
            ->leftJoin('ag.attributeGroupTranslations', 'agt')
            ->andWhere($qb->expr()->eq('av.node', ':attributable'))
            ->andWhere($qb->expr()->eq('at.translation', ':translation'))
            ->andWhere($qb->expr()->eq('agt.translation', ':translation'))
            ->addOrderBy('av.position', 'ASC')
            ->setParameter('attributable', $attributable)
            ->setParameter('translation', $translation)
            ->setCacheable(true)
            ->getQuery()
            ->getResult();
    }
}
