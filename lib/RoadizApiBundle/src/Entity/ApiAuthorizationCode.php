<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Repository\ApiAuthorizationCodeRepository;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Single-use authorization code of the browser login flow (OAuth 2.0 authorization code with
 * PKCE S256 for a native client or a browser application), exchanged for a personal API token.
 *
 * Only the SHA-256 hash of the code is stored. The token options (name, read-only, administration, lifetime)
 * are those the user consented to.
 */
#[ORM\Entity(repositoryClass: ApiAuthorizationCodeRepository::class),
    ORM\Table(name: 'api_authorization_codes'),
    ORM\UniqueConstraint(name: 'uniq_api_authorization_codes_code_hash', columns: ['code_hash']),
    ORM\Index(name: 'idx_api_authorization_codes_expires_at', columns: ['expires_at'])]
class ApiAuthorizationCode
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class),
            ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $codeHash,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $clientName,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $redirectUri,
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $codeChallenge,
        #[ORM\Column(type: Types::BOOLEAN)]
        private bool $readOnly,
        /** In days, null for the default lifetime. */
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $lifetime,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
        private bool $administration = true,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function hasAdministration(): bool
    {
        return $this->administration;
    }

    public function getLifetime(): ?int
    {
        return $this->lifetime;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
