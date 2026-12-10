<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;

/**
 * Custom form queries of the administration API.
 *
 * @extends ServiceEntityRepository<CustomForm>
 */
final class AdminCustomFormRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomForm::class);
    }

    /**
     * Custom forms whose name or display name contains `$search`, most recently updated first.
     * CustomFormVoter::READ of Core only needs ROLE_ACCESS_CUSTOMFORMS: no restriction here.
     *
     * @return array{list<CustomForm>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $qb = $this->createQueryBuilder('cf')
            ->andWhere('LOWER(cf.name) LIKE :search OR LOWER(cf.displayName) LIKE :search')
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')
            ->addOrderBy('cf.updatedAt', 'DESC')
            ->addOrderBy('cf.id', 'ASC');
        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }
}
