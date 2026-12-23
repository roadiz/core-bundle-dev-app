<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Authentication of the current administration request, read from the security token of the
 * request on every call: the current ApiToken is never stored in a service (stateless workers).
 *
 * Defense in depth for admin providers and processors: whatever the project's security.yaml,
 * they only serve a personal token authenticated by the `api_admin` firewall, for a reloaded
 * User entity with ROLE_BACKEND_USER (a JWT accepted by another firewall never qualifies).
 */
final readonly class AdminAuthentication
{
    public const string FIREWALL = 'api_admin';
    public const string TOKEN_ID = 'rz_api_token_id';
    /** Session of the token (ApiToken::getFamily()), null unless issued to a browser application. */
    public const string TOKEN_FAMILY = 'rz_api_token_family';
    public const string TOKEN_NAME = 'rz_api_token_name';
    public const string READ_ONLY = Actor::READ_ONLY_ATTRIBUTE;
    /**
     * `true` on a token issued without administration: its roles are already reduced when the security token is
     * created (AdminTokenAttributesListener), the attribute only reports it.
     */
    public const string NO_ADMIN = 'rz_no_admin';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private AuthorizationCheckerInterface $authorizationChecker,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Whether the security token was created by the `api_admin` firewall from a personal token.
     *
     * @phpstan-assert-if-true PostAuthenticationToken $token
     */
    public static function isAdminToken(?TokenInterface $token): bool
    {
        return $token instanceof PostAuthenticationToken
            && self::FIREWALL === $token->getFirewallName()
            && $token->hasAttribute(self::TOKEN_ID)
            && \is_int($token->getAttribute(self::TOKEN_ID));
    }

    /**
     * @throws UnauthorizedHttpException
     */
    public function getUser(): User
    {
        $user = $this->getToken()->getUser();
        \assert($user instanceof User);

        return $user;
    }

    /**
     * Actor of the current request, to pass to services that vote for an explicit actor.
     *
     * @throws UnauthorizedHttpException
     */
    public function getActor(): Actor
    {
        return Actor::fromToken($this->getToken());
    }

    /**
     * @throws UnauthorizedHttpException
     */
    public function getApiTokenId(): int
    {
        $id = $this->getToken()->getAttribute(self::TOKEN_ID);
        \assert(\is_int($id));

        return $id;
    }

    /**
     * Whether $apiToken serves the current request, or belongs to the session of the token serving it.
     *
     * @throws UnauthorizedHttpException
     */
    public function isCurrentSession(ApiToken $apiToken): bool
    {
        $family = $this->getToken()->getAttributes()[self::TOKEN_FAMILY] ?? null;

        return $apiToken->isOfSession($this->getApiTokenId(), \is_string($family) ? $family : null);
    }

    /**
     * Same rule as ReadOnlyTokenListener: only an explicit `false` makes a token writable.
     *
     * @throws UnauthorizedHttpException
     */
    public function isReadOnly(): bool
    {
        return false !== ($this->getToken()->getAttributes()[self::READ_ONLY] ?? true);
    }

    /**
     * @throws UnauthorizedHttpException
     */
    public function hasAdministration(): bool
    {
        return true !== ($this->getToken()->getAttributes()[self::NO_ADMIN] ?? false);
    }

    /**
     * Roles of the security token (not of the User entity): those of a token without administration are reduced.
     *
     * @return list<string>
     *
     * @throws UnauthorizedHttpException
     */
    public function getRoleNames(): array
    {
        return array_values($this->getToken()->getRoleNames());
    }

    /**
     * @throws UnauthorizedHttpException
     */
    private function getToken(): TokenInterface
    {
        $token = $this->tokenStorage->getToken();
        if (
            !self::isAdminToken($token)
            || !($user = $token->getUser()) instanceof User
            || !$this->entityManager->contains($user)
            || !$this->authorizationChecker->isGranted('ROLE_BACKEND_USER')
        ) {
            throw new UnauthorizedHttpException('Bearer', 'A personal API token is required.');
        }

        return $token;
    }
}
