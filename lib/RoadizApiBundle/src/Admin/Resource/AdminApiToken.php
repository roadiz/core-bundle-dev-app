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
        /** End of the session of a browser application, which may renew its token until then; null for any other token. */
        public ?\DateTimeImmutable $sessionExpiresAt,
        public ?\DateTimeImmutable $lastUsedAt,
        /** Whether this token, or a former one of its session, authenticates the current request. */
        public bool $current,
    ) {
    }

    public static function fromEntity(ApiToken $token, bool $current): self
    {
        return new self(
            $token,
            $token->getId() ?? throw new \LogicException('Only persisted tokens are exposed.'),
            $token->getName(),
            $token->isReadOnly(),
            $token->hasAdministration(),
            $token->getCreatedFrom()->value,
            $token->getCreatedAt(),
            $token->getExpiresAt(),
            $token->getSessionExpiresAt(),
            $token->getLastUsedAt(),
            $current,
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): ApiToken
    {
        return $this->entity;
    }
}
