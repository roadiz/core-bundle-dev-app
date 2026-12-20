<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Reference;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Queries on the declared references (EntityReferences) of any target entity: referrers of
 * some targets, "unused" condition, referrer counts. Unsecured: callers filter what the actor
 * may read.
 */
final readonly class EntityReferenceQueries
{
    public function __construct(
        private EntityReferences $references,
        private ManagerRegistry $managerRegistry,
    ) {
    }

    /**
     * Referrers (aliased `$alias`) of the targets, joined to them as `{$alias}_target`; selects
     * nothing yet.
     *
     * @param non-empty-list<int|string> $targetIds
     */
    public function createReferrerQueryBuilder(EntityReference $reference, array $targetIds, string $alias): QueryBuilder
    {
        return $this->entityManager($reference->source)->createQueryBuilder()
            ->from($reference->source, $alias)
            ->innerJoin($alias.'.'.$reference->association, $alias.'_target')
            ->andWhere(\sprintf('%s IN (:%s_targets)', $this->targetId($reference, $alias), $alias))
            ->setParameter($alias.'_targets', $targetIds);
    }

    /**
     * DQL of the target id in a createReferrerQueryBuilder() query.
     */
    public function targetId(EntityReference $reference, string $alias): string
    {
        return $alias.'_target.'.$this->entityManager($reference->target)->getClassMetadata($reference->target)->getSingleIdentifierFieldName();
    }

    /**
     * DQL condition on the entity of `$targetClass` aliased `$alias`: no declared reference uses
     * it. Subquery aliases start with `{$alias}_ref`.
     *
     * @param class-string $targetClass
     */
    public function unusedCondition(string $alias, string $targetClass): string
    {
        $id = $alias.'.'.$this->entityManager($targetClass)->getClassMetadata($targetClass)->getSingleIdentifierFieldName();
        $conditions = [];
        foreach ($this->references->forTarget($targetClass) as $i => $reference) {
            $referrer = $alias.'_ref'.$i;
            $conditions[] = \sprintf(
                '%s NOT IN (SELECT %s FROM %s %s INNER JOIN %s.%s %s_target)',
                $id,
                $this->targetId($reference, $referrer),
                $reference->source,
                $referrer,
                $referrer,
                $reference->association,
                $referrer,
            );
        }

        return [] === $conditions ? '1 = 1' : '('.implode(' AND ', $conditions).')';
    }

    /**
     * Referrers of each target by referrer class (the references of one class summed), one query
     * per declared reference. A target without referrer is missing.
     *
     * @param class-string               $targetClass
     * @param non-empty-list<int|string> $targetIds
     *
     * @return array<int|string, array<class-string, int>> referrer counts by target id
     */
    public function countReferrers(string $targetClass, array $targetIds): array
    {
        $counts = [];
        foreach ($this->references->forTarget($targetClass) as $reference) {
            $target = $this->targetId($reference, 'r');
            $rows = $this->createReferrerQueryBuilder($reference, $targetIds, 'r')
                ->select($target.' AS target', 'COUNT(DISTINCT r) AS total')
                ->groupBy($target)
                ->getQuery()
                ->getScalarResult();
            foreach ($rows as $row) {
                $target = is_numeric($row['target']) ? (int) $row['target'] : (string) $row['target'];
                $counts[$target][$reference->source] = ($counts[$target][$reference->source] ?? 0) + (int) $row['total'];
            }
        }

        return $counts;
    }

    /**
     * @param class-string $class
     */
    private function entityManager(string $class): EntityManagerInterface
    {
        $manager = $this->managerRegistry->getManagerForClass($class);

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException(\sprintf('%s is not managed by a Doctrine ORM entity manager.', $class));
    }
}
