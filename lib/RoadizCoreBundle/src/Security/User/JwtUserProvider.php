<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\User;

use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\PayloadAwareUserProviderInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Builds the user of each JWT from its own payload only.
 *
 * Replaces the `lexik_jwt` user provider, which keeps users in memory by identifier:
 * in a long-running worker, a token would then receive the roles of another token
 * previously sent for the same identifier.
 */
final class JwtUserProvider implements PayloadAwareUserProviderInterface
{
    /**
     * @param class-string<JWTUserInterface> $class
     */
    public function __construct(private readonly string $class)
    {
    }

    public function loadUserByIdentifier(string $identifier, array $payload = []): UserInterface
    {
        return $this->loadUserByIdentifierAndPayload($identifier, $payload);
    }

    public function loadUserByIdentifierAndPayload(string $identifier, array $payload): UserInterface
    {
        if ('' === $identifier) {
            throw new UserNotFoundException('JWT has no user identifier.');
        }

        return $this->class::createFromPayload($identifier, $payload);
    }

    /**
     * @deprecated use loadUserByIdentifierAndPayload()
     */
    public function loadUserByUsernameAndPayload(string $username, array $payload): UserInterface
    {
        return $this->loadUserByIdentifierAndPayload($username, $payload);
    }

    public function supportsClass(string $class): bool
    {
        return $class === $this->class || is_subclass_of($class, JWTUserInterface::class);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        return $user;
    }
}
