<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * @extends ServiceEntityRepository<ApiToken>
 */
final class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function findOneBySecretHash(string $secretHash): ?ApiToken
    {
        return $this->findOneBy(['secretHash' => $secretHash]);
    }

    /**
     * Token of $user only, active or not: another user's token is never returned.
     */
    public function findOneOwnedBy(int $id, User $user): ?ApiToken
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }

    /**
     * @return list<ApiToken> active (not revoked, not expired) tokens of $user, newest first
     */
    public function findActiveByUser(User $user): array
    {
        /** @var list<ApiToken> $tokens */
        $tokens = $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();

        return $tokens;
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
