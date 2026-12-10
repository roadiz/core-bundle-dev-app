<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Model\AttributeValueInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<AttributeValueTranslation>
 */
final class AttributeValueTranslationRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, AttributeValueTranslation::class, $dispatcher);
    }

    public function findOneByValueAndTranslation(AttributeValueInterface $attributeValue, TranslationInterface $translation): ?AttributeValueTranslation
    {
        return $this->createQueryBuilder('avt')
            ->andWhere('avt.attributeValue = :attributeValue')
            ->andWhere('avt.translation = :translation')
            ->setParameter('attributeValue', $attributeValue)
            ->setParameter('translation', $translation)
            // Duplicates may remain until the unique index migration has run: the first one wins, as before.
            ->orderBy('avt.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
