<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminReferrerDescriberInterface;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceQueries;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Usage queries of the declared references (ReferenceUsageContributor): the referrers of a
 * subject restricted by their describer (AdminReferrerDescriberInterface), paged or counted by
 * subject, and helpers for describers.
 */
final readonly class AdminReferenceRepository
{
    private const string ALIAS = 'r';

    public function __construct(
        private EntityReferenceQueries $queries,
        private ManagerRegistry $managerRegistry,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * One page of the readable items referring to the subject, and their total.
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function findUsage(EntityReference $reference, AdminReferrerDescriberInterface $describer, int|string $subjectId, int $offset, int $limit): array
    {
        $qb = $this->queries->createReferrerQueryBuilder($reference, [$subjectId], self::ALIAS);
        $item = $describer->restrict($qb, self::ALIAS, $reference);
        if (null === $item) {
            return [[], 0];
        }
        $total = (int) (clone $qb)->select('COUNT(DISTINCT '.$item.')')->getQuery()->getSingleScalarResult();
        if ($limit < 1 || $offset >= $total) {
            return [[], $total];
        }

        return [$describer->describe($qb, self::ALIAS, $item, $offset, $limit), $total];
    }

    /**
     * Readable items referring to each subject, in one query grouped by subject.
     *
     * @param non-empty-list<int|string> $subjectIds
     *
     * @return array<int|string, int> by subject id, a subject without item missing
     */
    public function countUsage(EntityReference $reference, AdminReferrerDescriberInterface $describer, array $subjectIds): array
    {
        $qb = $this->queries->createReferrerQueryBuilder($reference, $subjectIds, self::ALIAS);
        $item = $describer->restrict($qb, self::ALIAS, $reference);
        if (null === $item) {
            return [];
        }
        $target = $this->queries->targetId($reference, self::ALIAS);
        $rows = $qb->select($target.' AS target', 'COUNT(DISTINCT '.$item.') AS total')
            ->groupBy($target)
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[self::key($row['target'])] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Restricts the query to the items granted `$attribute` by the voters: loads every distinct
     * item of the query (entities of `$class` whose id is `$item`) and votes on each. For small
     * groups only (e.g. the tags holding a document).
     *
     * @param class-string $class
     *
     * @return bool false when none is granted (the query is then left unrestricted)
     */
    public function restrictToGranted(QueryBuilder $qb, string $item, string $class, string $attribute): bool
    {
        $granted = [];
        foreach ($this->findEntities($class, $this->findItemIds($qb, $item)) as $id => $entity) {
            if ($this->authorizationChecker->isGranted($attribute, $entity)) {
                $granted[] = $id;
            }
        }
        if ([] === $granted) {
            return false;
        }
        $parameter = 'granted'.\count($qb->getParameters());
        $qb->andWhere(\sprintf('%s IN (:%s)', $item, $parameter))->setParameter($parameter, $granted);

        return true;
    }

    /**
     * One page of the distinct items of the query sorted by id, as entities of `$class`.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function findItems(QueryBuilder $qb, string $item, string $class, int $offset, int $limit): array
    {
        return array_values($this->findEntities($class, $this->findItemIds($qb, $item, $offset, $limit)));
    }

    /**
     * @return list<int|string> distinct item ids of the query, sorted
     */
    private function findItemIds(QueryBuilder $qb, string $item, int $offset = 0, ?int $limit = null): array
    {
        $rows = (clone $qb)->select('DISTINCT '.$item.' AS id')
            ->orderBy($item)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(fn (array $row) => self::key($row['id']), $rows));
    }

    /**
     * @template T of object
     *
     * @param class-string<T>  $class
     * @param list<int|string> $ids
     *
     * @return array<int|string, T> by id, in the order of `$ids`
     */
    private function findEntities(string $class, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $manager = $this->managerRegistry->getManagerForClass($class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(\sprintf('%s is not managed by a Doctrine ORM entity manager.', $class));
        }
        $metadata = $manager->getClassMetadata($class);
        $entities = array_fill_keys($ids, null);
        foreach ($manager->getRepository($class)->findBy([$metadata->getSingleIdentifierFieldName() => $ids]) as $entity) {
            $id = $metadata->getIdentifierValues($entity);
            $entities[self::key(reset($id))] = $entity;
        }

        return array_filter($entities, fn (?object $entity) => null !== $entity);
    }

    private static function key(mixed $id): int|string
    {
        return match (true) {
            \is_int($id) => $id,
            \is_string($id) && ctype_digit($id) => (int) $id,
            \is_string($id), $id instanceof \Stringable => (string) $id,
            default => throw new \LogicException('An entity id must be an integer, a string or a UID.'),
        };
    }
}
