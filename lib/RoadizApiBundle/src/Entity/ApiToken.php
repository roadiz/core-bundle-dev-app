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
 */
#[ORM\Entity(repositoryClass: ApiTokenRepository::class),
    ORM\Table(name: 'api_tokens'),
    ORM\UniqueConstraint(name: 'uniq_api_tokens_secret_hash', columns: ['secret_hash'])]
class ApiToken
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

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

    public function isActive(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return null === $this->revokedAt && $this->expiresAt > $now;
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }
}
