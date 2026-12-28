<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A personal token of any user, for superadmins (`/api/admin/users/{id}/tokens`). Never exposes the secret nor its
 * hash.
 *
 * @internal
 */
final readonly class AdminUserApiToken implements AdminResourceInterface
{
    public function __construct(
        private ApiToken $entity,
        public int $id,
        /** Id of the user owning the token. */
        public int $user,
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
    ) {
    }

    public static function fromEntity(ApiToken $token): self
    {
        return new self(
            $token,
            $token->getId() ?? throw new \LogicException('Only persisted tokens are exposed.'),
            $token->getUser()->getId() ?? throw new \LogicException('Only tokens of persisted users are exposed.'),
            $token->getName(),
            $token->isReadOnly(),
            $token->hasAdministration(),
            $token->getCreatedFrom()->value,
            $token->getCreatedAt(),
            $token->getExpiresAt(),
            $token->getSessionExpiresAt(),
            $token->getLastUsedAt(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): ApiToken
    {
        return $this->entity;
    }
}
