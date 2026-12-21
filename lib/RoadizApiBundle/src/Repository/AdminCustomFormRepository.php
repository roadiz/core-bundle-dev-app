<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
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
    /** Sortable custom form fields. */
    public const array ORDER_FIELDS = ['id', 'name', 'displayName', 'createdAt', 'updatedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomForm::class);
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<CustomForm> the custom forms of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }

    /**
     * Custom forms whose name or display name contains `$search`, most recently updated first.
     * CustomFormVoter::READ of Core only needs ROLE_ACCESS_CUSTOMFORMS: no restriction here.
     *
     * @return array{list<CustomForm>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $qb = $this->searchQueryBuilder($search)
            ->addOrderBy('cf.updatedAt', 'DESC')
            ->addOrderBy('cf.id', 'ASC');
        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Sorted custom form list, with a unique tiebreaker (id) for a stable pagination.
     *
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'> $order
     */
    public function createAdminListQueryBuilder(?string $search, array $order = []): QueryBuilder
    {
        $qb = null !== $search ? $this->searchQueryBuilder($search) : $this->createQueryBuilder('cf');
        foreach ($order as $field => $direction) {
            $qb->addOrderBy('cf.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('cf.id', 'ASC');
        }

        return $qb;
    }

    /**
     * Custom forms whose name or display name contains `$search`.
     */
    private function searchQueryBuilder(string $search): QueryBuilder
    {
        return $this->createQueryBuilder('cf')
            ->andWhere('LOWER(cf.name) LIKE :search OR LOWER(cf.displayName) LIKE :search')
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%');
    }
}
