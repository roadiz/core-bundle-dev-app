<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRotator;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * `access_token` handler of the `api_admin` firewall: accepts active personal tokens (`rzp_…`)
 * only, never a JWT. The firewall provider reloads the User entity, and the badge attributes are
 * copied onto the security token by AdminTokenAttributesListener.
 *
 * A rotated token is accepted for ApiToken::ROTATION_GRACE seconds; later, it revokes its session (ApiTokenRotator),
 * unless a refresh token renews the session: it then works until it expires.
 */
final readonly class ApiTokenHandler implements AccessTokenHandlerInterface
{
    /** lastUsedAt is written at most once per interval: N requests do not mean N writes. */
    private const string LAST_USED_INTERVAL = '-5 minutes';

    public function __construct(
        private ApiTokenRepository $apiTokenRepository,
        private ApiTokenRotator $apiTokenRotator,
    ) {
    }

    #[\Override]
    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if (!str_starts_with($accessToken, ApiTokenIssuer::SECRET_PREFIX)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        // revokedAt in SQL: a managed instance may predate a bulk revocation (ApiTokenRevocationListener).
        $token = $this->apiTokenRepository->findOneNotRevokedBySecretHash(ApiTokenIssuer::hashSecret($accessToken));
        $now = new \DateTimeImmutable();
        if (true === $token?->isReplayed($now)) {
            $this->apiTokenRotator->revokeReplayed($token);
        }
        if (null === $token || null === $token->getId() || !$token->isActive($now)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        $this->touch($token, $now);

        return new UserBadge($token->getUser()->getUserIdentifier(), null, [
            AdminAuthentication::TOKEN_ID => $token->getId(),
            AdminAuthentication::TOKEN_FAMILY => $token->getFamily(),
            AdminAuthentication::TOKEN_NAME => $token->getName(),
            AdminAuthentication::READ_ONLY => $token->isReadOnly(),
            AdminAuthentication::NO_ADMIN => !$token->hasAdministration(),
        ]);
    }

    private function touch(ApiToken $token, \DateTimeImmutable $now): void
    {
        $lastUsedAt = $token->getLastUsedAt();
        if (null !== $lastUsedAt && $lastUsedAt > $now->modify(self::LAST_USED_INTERVAL)) {
            return;
        }

        $this->apiTokenRepository->touchLastUsedAt($token, $now);
    }
}
