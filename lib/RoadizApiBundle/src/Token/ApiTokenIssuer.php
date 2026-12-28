<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\UserChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Issues personal API tokens. Every issuing path (console, CLI login, browser flow) goes through
 * this service, which enforces the common condition: a User entity with ROLE_BACKEND_USER that
 * the UserChecker accepts. The owner is notified by email of every issued token.
 *
 * @internal
 */
final readonly class ApiTokenIssuer
{
    public const string SECRET_PREFIX = 'rzp_';
    /** Distinct prefix: a refresh token is never accepted as an access token. */
    public const string REFRESH_PREFIX = 'rzr_';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RoleHierarchyInterface $roleHierarchy,
        private UserChecker $userChecker,
        private MessageBusInterface $messageBus,
        #[Autowire('%roadiz_api.admin.token_default_lifetime%')]
        private int $defaultLifetime,
        #[Autowire('%roadiz_api.admin.token_max_lifetime%')]
        private int $maxLifetime,
    ) {
    }

    /**
     * Plain SHA-256 on purpose: the secret holds 256 bits from random_bytes(32), out of brute-force
     * reach. Password hashers (bcrypt, argon) only protect low-entropy secrets, are salted (which
     * would break the indexed lookup by secret_hash) and would cost tens of ms per request.
     * Changing the algorithm would invalidate every existing token.
     */
    public static function hashSecret(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @param int|null                $lifetime         in days, defaults to `roadiz_api.admin.token_default_lifetime`
     * @param int|null                $lifetimeMinutes  in minutes, replaces $lifetime (browser applications)
     * @param bool                    $administration   false: the token is never granted `roadiz_api.admin.administration_roles`
     * @param \DateTimeImmutable|null $sessionExpiresAt opens a session (browser applications), whose token may be
     *                                                  rotated (ApiTokenRotator) but never lives beyond this date
     * @param bool                    $refreshToken     the session is renewed by a refresh token, not by its access token
     *
     * @return array{token: ApiToken, secret: string, refreshSecret: string|null} the secrets are never stored: show them once
     *
     * @throws AuthenticationException   when the user is not a back-office user or the UserChecker refuses it
     * @throws \InvalidArgumentException when the name or the lifetime is not allowed
     */
    public function issue(
        User $user,
        string $name,
        ApiTokenOrigin $origin,
        bool $readOnly = false,
        ?int $lifetime = null,
        ?int $lifetimeMinutes = null,
        bool $administration = true,
        ?\DateTimeImmutable $sessionExpiresAt = null,
        bool $refreshToken = false,
    ): array {
        if ($refreshToken && null === $sessionExpiresAt) {
            throw new \LogicException('Only a session has a refresh token.');
        }
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('Token name must be between 1 and 255 characters.');
        }
        $lifetime ??= $this->defaultLifetime;
        if ($lifetime < 1 || $lifetime > $this->maxLifetime) {
            throw new \InvalidArgumentException(\sprintf('Token lifetime must be between 1 and %d days.', $this->maxLifetime));
        }
        if (null !== $lifetimeMinutes && ($lifetimeMinutes < 1 || $lifetimeMinutes > 1440 * $this->maxLifetime)) {
            throw new \InvalidArgumentException(\sprintf('Token lifetime must be between 1 and %d minutes.', 1440 * $this->maxLifetime));
        }
        $this->checkOwner($user);

        $secret = self::generateSecret();
        $refreshSecret = $refreshToken ? self::generateRefreshSecret() : null;
        $expiresAt = new \DateTimeImmutable(null !== $lifetimeMinutes ? \sprintf('+%d minutes', $lifetimeMinutes) : \sprintf('+%d days', $lifetime));
        $token = new ApiToken(
            $user,
            $name,
            self::hashSecret($secret),
            $readOnly,
            null !== $sessionExpiresAt ? min($expiresAt, $sessionExpiresAt) : $expiresAt,
            $origin,
            $administration,
            null !== $sessionExpiresAt ? bin2hex(random_bytes(16)) : null,
            $sessionExpiresAt,
            null !== $refreshSecret ? self::hashSecret($refreshSecret) : null,
        );
        $this->entityManager->persist($token);
        $this->entityManager->flush();
        // Asynchronous: a mailer failure never prevents issuing the token. Never carries the secret.
        // A dispatch failure throws before the secret is returned: an unnotified token is unusable.
        $this->messageBus->dispatch(new ApiTokenIssuedMessage($token->getId() ?? throw new \LogicException('Token was not persisted.')));

        return ['token' => $token, 'secret' => $secret, 'refreshSecret' => $refreshSecret];
    }

    public static function generateSecret(): string
    {
        return self::SECRET_PREFIX.bin2hex(random_bytes(32));
    }

    public static function generateRefreshSecret(): string
    {
        return self::REFRESH_PREFIX.bin2hex(random_bytes(32));
    }

    /**
     * @throws AuthenticationException when the user is not a back-office user or the UserChecker refuses it
     */
    public function checkOwner(User $user): void
    {
        if (!\in_array('ROLE_BACKEND_USER', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true)) {
            throw new CustomUserMessageAccountStatusException('API tokens are only issued to back-office users.');
        }
        $this->userChecker->checkPreAuth($user);
        $this->userChecker->checkPostAuth($user);
    }
}
