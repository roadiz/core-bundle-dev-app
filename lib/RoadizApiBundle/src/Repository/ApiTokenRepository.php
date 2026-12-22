<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<ApiToken>
 *
 * @internal
 */
final class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function findOneNotRevokedBySecretHash(string $secretHash): ?ApiToken
    {
        return $this->findOneBy(['secretHash' => $secretHash, 'revokedAt' => null]);
    }

    /**
     * Bulk update: managed ApiToken instances are not refreshed, so readers must filter revoked
     * tokens in SQL (findOneNotRevokedBySecretHash).
     *
     * @return int number of revoked tokens
     */
    public function revokeAllOfUser(User $user): int
    {
        return (int) $this->createQueryBuilder('t')
            ->update()
            ->set('t.revokedAt', ':now')
            ->where('t.user = :user')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    /**
     * Token of $user only, active or not: another user's token is never returned.
     */
    public function findOneOwnedBy(int $id, User $user): ?ApiToken
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }

    /**
     * Active (not revoked, not expired) tokens of $user, newest first.
     */
    public function createActiveByUserQueryBuilder(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTimeImmutable());
    }

    /**
     * @return int number of deleted tokens, expired or revoked before $before
     */
    public function deleteInactiveSince(\DateTimeImmutable $before): int
    {
        return (int) $this->createQueryBuilder('t')
            ->delete()
            ->where('t.expiresAt < :before')
            ->orWhere('t.revokedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * Direct DBAL update, never a flush of the shared entity manager: a flush here would also
     * write any other managed entity changed later in the request (e.g. during a dry run).
     */
    public function touchLastUsedAt(ApiToken $token, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->update(
            $this->getClassMetadata()->getTableName(),
            ['last_used_at' => $now],
            ['id' => $token->getId()],
            ['last_used_at' => Types::DATETIME_IMMUTABLE, 'id' => Types::INTEGER],
        );
    }
}
