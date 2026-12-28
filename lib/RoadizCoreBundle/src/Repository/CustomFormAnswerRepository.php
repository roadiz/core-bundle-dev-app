<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class CustomFormAnswerRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, CustomFormAnswer::class, $dispatcher);
    }

    /**
     * Marks the answer as processed unless it already is, in one conditional UPDATE: of concurrent writers, only one
     * changes the row.
     *
     * @return bool whether the row was changed
     */
    public function markProcessed(CustomFormAnswer $answer, ?string $processedBy, \DateTime $processedAt): bool
    {
        $qb = $this->createQueryBuilder('cfa');

        return 1 === (int) $qb->update()
            ->set('cfa.processedAt', ':processedAt')
            ->set('cfa.processedBy', ':processedBy')
            ->andWhere($qb->expr()->eq('cfa.id', ':id'))
            ->andWhere($qb->expr()->isNull('cfa.processedAt'))
            ->setParameter('processedAt', $processedAt)
            ->setParameter('processedBy', $processedBy)
            ->setParameter('id', $answer->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Marks the answer as not processed if it is, in one conditional UPDATE.
     *
     * @return bool whether the row was changed
     */
    public function markUnprocessed(CustomFormAnswer $answer): bool
    {
        $qb = $this->createQueryBuilder('cfa');

        return 1 === (int) $qb->update()
            ->set('cfa.processedAt', 'NULL')
            ->set('cfa.processedBy', 'NULL')
            ->andWhere($qb->expr()->eq('cfa.id', ':id'))
            ->andWhere($qb->expr()->isNotNull('cfa.processedAt'))
            ->setParameter('id', $answer->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Replaces the identifier of who processed answers, when the user is renamed, or with null when it is deleted.
     *
     * @return int the number of answers changed
     */
    public function replaceProcessedBy(string $userIdentifier, ?string $replacement): int
    {
        // `system` names the console, never an account.
        if ('system' === $userIdentifier) {
            return 0;
        }
        $qb = $this->createQueryBuilder('cfa');

        return (int) $qb->update()
            ->set('cfa.processedBy', ':replacement')
            ->andWhere($qb->expr()->eq('cfa.processedBy', ':userIdentifier'))
            ->setParameter('replacement', $replacement)
            ->setParameter('userIdentifier', $userIdentifier)
            ->getQuery()
            ->execute();
    }

    public function countByCustomForm(CustomForm $customForm): int
    {
        $qb = $this->createQueryBuilder('cfa');

        return (int) $qb->select('COUNT(cfa.id)')
            ->andWhere($qb->expr()->eq('cfa.customForm', ':customForm'))
            ->setParameter('customForm', $customForm)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Answers of a custom form, latest first, loaded one by one.
     *
     * @return iterable<CustomFormAnswer>
     */
    public function findForExport(CustomForm $customForm): iterable
    {
        $qb = $this->createQueryBuilder('cfa');

        return $qb->andWhere($qb->expr()->eq('cfa.customForm', ':customForm'))
            ->setParameter('customForm', $customForm)
            ->orderBy('cfa.submittedAt', 'DESC')
            ->getQuery()
            ->toIterable();
    }

    protected function getCustomFormSubmittedBeforeQueryBuilder(): QueryBuilder
    {
        $qb = $this->createQueryBuilder('cfa');

        return $qb->andWhere($qb->expr()->eq('cfa.customForm', ':customForm'))
                  ->andWhere($qb->expr()->lte('cfa.submittedAt', ':submittedAt'));
    }

    /**
     * @return Paginator<CustomFormAnswer>
     */
    public function findByCustomFormSubmittedBefore(CustomForm $customForm, \DateTime $submittedAt): Paginator
    {
        $qb = $this->getCustomFormSubmittedBeforeQueryBuilder()
            ->setParameter(':customForm', $customForm)
            ->setParameter(':submittedAt', $submittedAt);

        return new Paginator($qb->getQuery());
    }

    /**
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function deleteByCustomFormSubmittedBefore(CustomForm $customForm, \DateTime $submittedAt): int
    {
        $qb = $this->getCustomFormSubmittedBeforeQueryBuilder()
            ->delete()
            ->setParameter(':customForm', $customForm)
            ->setParameter(':submittedAt', $submittedAt);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
