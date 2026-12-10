<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Setting;

/**
 * Setting queries of the administration API.
 *
 * @extends ServiceEntityRepository<Setting>
 */
final class AdminSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Setting::class);
    }

    /**
     * Settings whose name or description contains `$search` (never their value), with their
     * group, sorted by name. SettingVoter::READ of Core only needs ROLE_ACCESS_SETTINGS: no
     * restriction here.
     *
     * @return array{list<Setting>, int} a page and the total
     */
    public function search(string $search, int $offset, int $limit): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('sg')
            ->leftJoin('s.settingGroup', 'sg')
            ->andWhere('LOWER(s.name) LIKE :search OR LOWER(s.description) LIKE :search')
            ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')
            ->addOrderBy('s.name', 'ASC')
            ->addOrderBy('s.id', 'ASC');
        $paginator = new Paginator($qb->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }
}
