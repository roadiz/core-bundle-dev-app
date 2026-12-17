<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview\User;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class PreviewUser implements UserInterface
{
    /**
     * JWT claim (and security token attribute) marking a token issued for a PreviewUser:
     * API firewalls rebuild their users from the JWT payload, not as PreviewUser.
     */
    public const string JWT_CLAIM = 'preview';

    public function __construct(
        /** @var non-empty-string */
        private string $username,
        private array $roles = [],
    ) {
    }

    #[\Override]
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPassword(): string
    {
        throw new \BadMethodCallException('Preview user does not have a password');
    }

    public function getSalt(): string
    {
        throw new \BadMethodCallException('Preview user does not have a password salt');
    }

    #[\Override]
    public function eraseCredentials(): void
    {
        throw new \BadMethodCallException('Preview user cannot erase its credentials');
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    #[\Override]
    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    /**
     * Whether the token stands for a preview user rather than a real one.
     */
    public static function isPreviewToken(?TokenInterface $token): bool
    {
        if (null === $token) {
            return false;
        }

        return $token->getUser() instanceof self
            || ($token->hasAttribute(self::JWT_CLAIM) && true === $token->getAttribute(self::JWT_CLAIM));
    }
}
