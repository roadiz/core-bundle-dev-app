<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Personal API token (`rzp_…`) of a back-office user, accepted by the `api_admin` firewall.
 *
 * Only the SHA-256 hash of the secret is stored: the secret is shown once, when the token is issued.
 *
 * A browser application renews its token (ApiTokenRotator): each rotation adds a row to the `family` of the session,
 * which never outlives `sessionExpiresAt`. The current token of a session is the only one with a null `rotatedAt`.
 *
 * A session with a `refreshHash` is renewed by a refresh token (`rzr_…`), kept by the browser in an HttpOnly cookie
 * (RefreshCookie), and not by its access token: only the refresh token has a grace period and a replay detection, a
 * replaced access token works until it expires.
 */
#[ORM\Entity(repositoryClass: ApiTokenRepository::class),
    ORM\Table(name: 'api_tokens'),
    ORM\UniqueConstraint(name: 'uniq_api_tokens_secret_hash', columns: ['secret_hash']),
    ORM\UniqueConstraint(name: 'uniq_api_tokens_refresh_hash', columns: ['refresh_hash']),
    ORM\Index(name: 'idx_api_tokens_family', columns: ['family'])]
class ApiToken
{
    /**
     * Seconds during which a rotated token is still accepted: requests already sent, other tabs.
     */
    public const int ROTATION_GRACE = 30;

    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /** Start of the session: a rotation keeps it. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $rotatedAt = null;

    /** Secrets of the token replacing this one, encrypted with the secret that rotated this one (ApiTokenRotator). */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $sealedSuccessor = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class),
            ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $name,
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $secretHash,
        #[ORM\Column(type: Types::BOOLEAN)]
        private bool $readOnly,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: ApiTokenOrigin::class)]
        private ApiTokenOrigin $createdFrom,
        /** False: the administration roles (`roadiz_api.admin.administration_roles`) are never granted to this token. */
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
        private bool $administration = true,
        /** Shared by the successive tokens of a browser application session, null for any other token. */
        #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
        private ?string $family = null,
        /** No rotation goes beyond this date, set when the user consents. */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $sessionExpiresAt = null,
        /** SHA-256 hash of the refresh token of the session, null when the access token renews itself. */
        #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
        private ?string $refreshHash = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSecretHash(): string
    {
        return $this->secretHash;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function hasAdministration(): bool
    {
        return $this->administration;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedFrom(): ApiTokenOrigin
    {
        return $this->createdFrom;
    }

    public function getFamily(): ?string
    {
        return $this->family;
    }

    public function getSessionExpiresAt(): ?\DateTimeImmutable
    {
        return $this->sessionExpiresAt;
    }

    public function getRotatedAt(): ?\DateTimeImmutable
    {
        return $this->rotatedAt;
    }

    public function getSealedSuccessor(): ?string
    {
        return $this->sealedSuccessor;
    }

    /**
     * Whether the session is renewed by the refresh token of a cookie, never by its access token.
     */
    public function usesRefreshToken(): bool
    {
        return null !== $this->refreshHash;
    }

    /**
     * Whether this token authenticates.
     */
    public function isActive(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return null === $this->revokedAt && $this->expiresAt > $now && !$this->isReplayed($now);
    }

    /**
     * Whether this token authenticates, or its refresh token still gives a new one.
     */
    public function isRenewable(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        if (!$this->usesRefreshToken()) {
            return $this->isActive($now);
        }

        return null === $this->revokedAt && $this->sessionExpiresAt > $now && !$this->isGraceOver($now);
    }

    /**
     * Whether presenting this access token is a replay. Never with a refresh token: each tab keeps its own access
     * token, which works until it expires.
     */
    public function isReplayed(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return !$this->usesRefreshToken() && $this->isGraceOver($now);
    }

    /**
     * Whether this token was replaced for longer than ROTATION_GRACE: presenting again the secret that renewed it is a
     * replay.
     */
    public function isGraceOver(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return null !== $this->rotatedAt && $this->rotatedAt <= $now->modify(\sprintf('-%d seconds', self::ROTATION_GRACE));
    }

    /**
     * Only the tokens of a browser application session: a command-line or manually created token never is.
     */
    public function isRotatable(): bool
    {
        return ApiTokenOrigin::WEB === $this->createdFrom && null !== $this->family && null !== $this->sessionExpiresAt;
    }

    /**
     * Whether this token is the token $id, or belongs to the same session.
     */
    public function isOfSession(?int $id, ?string $family): bool
    {
        return (null !== $this->id && $this->id === $id) || (null !== $this->family && $this->family === $family);
    }

    /**
     * Replaces this token by a new one of the same session, with the same owner, name, access and end of session:
     * nothing comes from the request.
     */
    public function rotate(string $secretHash, string $sealedSuccessor, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now, ?string $refreshHash = null): self
    {
        if ($this->usesRefreshToken() !== (null !== $refreshHash)) {
            throw new \LogicException('A session keeps its way to be renewed.');
        }
        if (!$this->isRotatable() || null !== $this->rotatedAt || null === $this->sessionExpiresAt) {
            throw new \LogicException('This token cannot be rotated.');
        }

        $successor = new self(
            $this->user,
            $this->name,
            $secretHash,
            $this->readOnly,
            min($expiresAt, $this->sessionExpiresAt),
            $this->createdFrom,
            $this->administration,
            $this->family,
            $this->sessionExpiresAt,
            $refreshHash,
        );
        $successor->createdAt = $this->createdAt;
        $successor->lastUsedAt = $now;
        $this->rotatedAt = $now;
        $this->sealedSuccessor = $sealedSuccessor;

        return $successor;
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }
}
