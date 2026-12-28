<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @method Group|null findOneByName(string $name)
 * @method Group|null find($id, $lockMode = null, $lockVersion = null)
 * @method Group|null findOneBy(array $criteria, array $orderBy = null)
 * @method Group[]    findAll()
 * @method Group[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends EntityRepository<Group>
 */
final class GroupRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, Group::class, $dispatcher);
    }

    public function countMembers(Group $group): int
    {
        return (int) $this->membersQueryBuilder($group)
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Members as stored, whatever the loaded state of Group::$users (its inverse side).
     *
     * @return list<User>
     */
    public function findMembers(Group $group): array
    {
        /** @var list<User> $members */
        $members = $this->membersQueryBuilder($group)->select('u')->getQuery()->getResult();

        return $members;
    }

    private function membersQueryBuilder(Group $group): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->from(User::class, 'u')
            ->innerJoin('u.groups', 'g')
            ->andWhere('g.id = :group')
            ->setParameter('group', $group->getId());
    }
}
