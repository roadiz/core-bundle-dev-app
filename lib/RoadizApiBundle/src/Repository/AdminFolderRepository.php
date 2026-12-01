<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;

/**
 * Folder queries of the administration API.
 *
 * @extends ServiceEntityRepository<Folder>
 */
final class AdminFolderRepository extends ServiceEntityRepository
{
    /** Sortable folder fields. */
    public const array ORDER_FIELDS = ['id', 'folderName', 'position', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Folder::class);
    }

    /**
     * Sorted folder list, with a unique tiebreaker (id) for a stable pagination. FolderVoter::READ
     * of Core only needs ROLE_ACCESS_DOCUMENTS (required by the operation): no restriction here.
     *
     * @param array{search?: string, parent?: int}              $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('f');

        if (isset($filters['search'])) {
            $translations = $this->getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(ft.folder)')
                ->from(FolderTranslation::class, 'ft')
                ->andWhere('LOWER(ft.name) LIKE :search');
            $qb->andWhere($qb->expr()->orX('LOWER(f.folderName) LIKE :search', $qb->expr()->in('f.id', $translations->getDQL())))
                ->setParameter('search', '%'.addcslashes(mb_strtolower($filters['search']), '%_\\').'%');
        }
        if (isset($filters['parent'])) {
            $qb->andWhere('IDENTITY(f.parent) = :parent')->setParameter('parent', $filters['parent']);
        }

        foreach ($order as $field => $direction) {
            $qb->addOrderBy('f.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('f.id', 'ASC');
        }

        return $qb;
    }
}
