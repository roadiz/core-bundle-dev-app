<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;

/**
 * Custom form answer queries of the administration API. CustomFormAnswerVoter::READ of Core only needs
 * ROLE_ACCESS_CUSTOMFORMS (required by the listing): no restriction here.
 *
 * @extends ServiceEntityRepository<CustomFormAnswer>
 */
final class AdminCustomFormAnswerRepository extends ServiceEntityRepository
{
    /** Sortable answer fields. */
    public const array ORDER_FIELDS = ['id', 'submittedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomFormAnswer::class);
    }

    /**
     * Answers of a custom form, latest first by default, with a unique tiebreaker (id) for a stable pagination.
     * `locale` uses the (custom_form_id, locale) index, the default order the (custom_form_id, submitted_at) one.
     *
     * @param array{locale?: string, processed?: bool, after?: \DateTimeImmutable, before?: \DateTimeImmutable} $filters
     * @param array<value-of<self::ORDER_FIELDS>, 'ASC'|'DESC'>                                                 $order
     */
    public function createAdminListQueryBuilder(CustomForm $customForm, array $filters, array $order = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('cfa')
            ->andWhere('cfa.customForm = :customForm')
            ->setParameter('customForm', $customForm);

        if (isset($filters['locale'])) {
            $qb->andWhere('cfa.locale = :locale')->setParameter('locale', $filters['locale']);
        }
        if (isset($filters['processed'])) {
            $qb->andWhere($filters['processed'] ? 'cfa.processedAt IS NOT NULL' : 'cfa.processedAt IS NULL');
        }
        if (isset($filters['after'])) {
            $qb->andWhere('cfa.submittedAt >= :after')->setParameter('after', $filters['after']);
        }
        if (isset($filters['before'])) {
            $qb->andWhere('cfa.submittedAt <= :before')->setParameter('before', $filters['before']);
        }

        if ([] === $order) {
            $order = ['submittedAt' => 'DESC', 'id' => 'DESC'];
        }
        foreach ($order as $field => $direction) {
            $qb->addOrderBy('cfa.'.$field, $direction);
        }
        if (!isset($order['id'])) {
            $qb->addOrderBy('cfa.id', 'ASC');
        }

        return $qb;
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<CustomFormAnswer> the answers of these ids, sorted by id
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => $ids], ['id' => 'ASC']));
    }
}
