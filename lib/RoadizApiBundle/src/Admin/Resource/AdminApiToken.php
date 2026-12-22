<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A personal token of the current user (`/api/admin/me/tokens`). Never exposes the secret
 * nor its hash.
 *
 * @internal
 */
final readonly class AdminApiToken implements AdminResourceInterface
{
    public function __construct(
        private ApiToken $entity,
        public int $id,
        public string $name,
        public bool $readOnly,
        /** False: the administration roles are never granted to this token. */
        public bool $administration,
        public string $createdFrom,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $lastUsedAt,
        /** Whether this token authenticates the current request. */
        public bool $current,
    ) {
    }

    public static function fromEntity(ApiToken $token, int $currentTokenId): self
    {
        $id = $token->getId() ?? throw new \LogicException('Only persisted tokens are exposed.');

        return new self(
            $token,
            $id,
            $token->getName(),
            $token->isReadOnly(),
            $token->hasAdministration(),
            $token->getCreatedFrom()->value,
            $token->getCreatedAt(),
            $token->getExpiresAt(),
            $token->getLastUsedAt(),
            $id === $currentTokenId,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): ApiToken
    {
        return $this->entity;
    }
}
