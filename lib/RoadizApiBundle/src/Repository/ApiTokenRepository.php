<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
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

    public function findOneNotRevokedByRefreshHash(string $refreshHash): ?ApiToken
    {
        return $this->findOneBy(['refreshHash' => $refreshHash, 'revokedAt' => null]);
    }

    /**
     * Locks the row until the current transaction ends, and reads its latest committed state. Locks nothing else of
     * the session: revokeSession() locks its rows in order, a second lock taken here could deadlock with it.
     */
    public function findOneNotRevokedForUpdate(int $id): ?ApiToken
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Revokes the token and every other one of its session, rotated ones included (no grace), whatever rotation is
     * running: the update waits for its row lock, then reads the token it added. Bulk update, as revokeAllOfUser().
     *
     * @return int number of revoked tokens
     */
    public function revokeSession(ApiToken $token): int
    {
        $qb = $this->createQueryBuilder('t')
            ->update()
            ->set('t.revokedAt', ':now')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE);
        if (null !== $token->getFamily()) {
            $qb->andWhere('t.family = :family')->setParameter('family', $token->getFamily());
        } else {
            $qb->andWhere('t.id = :id')->setParameter('id', $token->getId());
        }

        return (int) $qb->getQuery()->execute();
    }

    /**
     * The current token of the session (never rotated), unless the session is over.
     */
    public function findCurrentOfFamily(string $family): ?ApiToken
    {
        $token = $this->findOneBy(['family' => $family, 'rotatedAt' => null, 'revokedAt' => null]);

        return true === $token?->isRenewable() ? $token : null;
    }

    /**
     * Forgets the encrypted successors no client may ask for any more: kept, they would lead from an old secret to the
     * current one.
     */
    public function clearSealedSuccessors(string $family): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.sealedSuccessor', 'NULL')
            ->where('t.family = :family')
            ->andWhere('t.sealedSuccessor IS NOT NULL')
            ->andWhere('t.rotatedAt <= :before')
            ->setParameter('family', $family)
            ->setParameter('before', new \DateTimeImmutable(\sprintf('-%d seconds', ApiToken::ROTATION_GRACE)), Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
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
     * Active token of $user only: another user's token is never returned. The id of a rotated token leads to the
     * current one of its session, so that a listing read before a rotation still revokes the session.
     */
    public function findOneActiveOwnedBy(int $id, User $user): ?ApiToken
    {
        $token = $this->findOneBy(['id' => $id, 'user' => $user, 'revokedAt' => null]);
        if (null !== $token?->getRotatedAt() && null !== $token->getFamily()) {
            return $this->findCurrentOfFamily($token->getFamily());
        }

        return true === $token?->isRenewable() ? $token : null;
    }

    /**
     * Active (not revoked, not expired) tokens of $user, newest first: one per session, rotated tokens are left out. A
     * session renewed by a refresh token stays listed, hence revocable, once its access token expired.
     */
    public function createActiveByUserQueryBuilder(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('t.rotatedAt IS NULL')
            ->andWhere('t.expiresAt > :now OR (t.refreshHash IS NOT NULL AND t.sessionExpiresAt > :now)')
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTimeImmutable());
    }

    /**
     * @return list<ApiToken>
     */
    public function findActiveByUser(User $user): array
    {
        return $this->createActiveByUserQueryBuilder($user)->getQuery()->getResult();
    }

    /**
     * Rotated tokens are only kept as long as their session may last, to detect their replay.
     *
     * @return int number of deleted tokens, expired or revoked before $before, or rotated in a session now over
     */
    public function deleteInactiveSince(\DateTimeImmutable $before): int
    {
        return (int) $this->createQueryBuilder('t')
            ->delete()
            ->where('t.rotatedAt IS NULL AND (t.revokedAt < :before OR (t.expiresAt < :before AND (t.refreshHash IS NULL OR t.sessionExpiresAt < :now)))')
            ->orWhere('t.rotatedAt IS NOT NULL AND t.sessionExpiresAt < :now')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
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
