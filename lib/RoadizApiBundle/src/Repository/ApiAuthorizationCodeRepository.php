<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\ApiAuthorizationCode;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<ApiAuthorizationCode>
 *
 * @internal
 */
final class ApiAuthorizationCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiAuthorizationCode::class);
    }

    public function findOneByCodeHash(string $codeHash): ?ApiAuthorizationCode
    {
        return $this->findOneBy(['codeHash' => $codeHash]);
    }

    /**
     * Deletes the code and tells whether this call deleted it: of two concurrent exchanges of the
     * same code, the database row lock lets only one of them delete the row. The code is then
     * detached, so that no later flush writes it again.
     */
    public function consume(ApiAuthorizationCode $code): bool
    {
        $deleted = (int) $this->createQueryBuilder('c')
            ->delete()
            ->where('c.id = :id')
            ->setParameter('id', $code->getId())
            ->getQuery()
            ->execute();
        $this->getEntityManager()->detach($code);

        return 1 === $deleted;
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('c')
            ->delete()
            ->where('c.expiresAt <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    public function deleteAllOfUser(User $user): int
    {
        return (int) $this->createQueryBuilder('c')
            ->delete()
            ->where('c.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }
}
