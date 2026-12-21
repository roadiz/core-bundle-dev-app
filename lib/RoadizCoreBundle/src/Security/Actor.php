<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Who an application service acts for: an authenticated token, voted on by the service,
 * or the system (console, installation importers, scheduled tasks), which is never voted on.
 *
 * Built from the security token of the current request only: never keep it in a service property.
 */
final readonly class Actor
{
    /**
     * Token attribute set by authenticators whose credentials only allow reading (e.g. read-only API tokens).
     * Such authenticators must always set it: a token without it (a back-office session) is writable.
     */
    public const string READ_ONLY_ATTRIBUTE = 'rz_read_only';

    private function __construct(
        public ?TokenInterface $token,
        public bool $readOnly,
    ) {
    }

    /**
     * The actor is read-only when the token carries a READ_ONLY_ATTRIBUTE attribute other than false.
     */
    public static function fromToken(TokenInterface $token): self
    {
        $readOnly = $token->hasAttribute(self::READ_ONLY_ATTRIBUTE)
            && false !== $token->getAttribute(self::READ_ONLY_ATTRIBUTE);

        return new self($token, $readOnly);
    }

    public static function system(): self
    {
        return new self(null, false);
    }

    /**
     * @phpstan-assert-if-false !null $this->token
     */
    public function isSystem(): bool
    {
        return null === $this->token;
    }

    /**
     * Context of a log written for this actor: the entity it is about, listed in its logs, and the "system" username.
     * The username of an authenticated actor is added by the logger, from the security token.
     *
     * @return array{entity?: object, username?: 'system'}
     */
    public function logContext(?object $entity = null): array
    {
        $context = null !== $entity ? ['entity' => $entity] : [];
        if ($this->isSystem()) {
            $context['username'] = 'system';
        }

        return $context;
    }
}
