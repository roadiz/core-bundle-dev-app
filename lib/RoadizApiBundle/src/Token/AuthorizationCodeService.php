<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiAuthorizationCode;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiAuthorizationCodeRepository;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Authorization codes of the browser login flow: issued on consent, exchanged once, within
 * CODE_LIFETIME seconds, for a personal API token (ApiTokenIssuer). A command-line client
 * (loopback redirect URI) gets a BROWSER token of the lifetime it asked for; a browser application
 * (declared redirect URI) gets a WEB token of `roadiz_api.admin.web_token_lifetime` minutes, which it may renew
 * (ApiTokenRotator) during `roadiz_api.admin.web_session_max_lifetime` hours from the consent: with a refresh cookie
 * (`web_cookie_redirect_uris`), or with the token itself when `web_bearer_rotation` allows it. Otherwise the session ends
 * with its first token.
 *
 * @internal
 */
final readonly class AuthorizationCodeService
{
    public const int CODE_LIFETIME = 60;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ApiAuthorizationCodeRepository $repository,
        private ApiTokenIssuer $issuer,
        #[Autowire('%roadiz_api.admin.web_token_lifetime%')]
        private int $webTokenLifetime,
        #[Autowire('%roadiz_api.admin.web_session_max_lifetime%')]
        private int $webSessionMaxLifetime,
        #[Autowire('%roadiz_api.admin.web_bearer_rotation%')]
        private bool $webBearerRotation,
        private RefreshCookie $refreshCookie,
    ) {
    }

    /**
     * @return string the code, never stored: only its SHA-256 hash is
     */
    public function createCode(User $user, AuthorizationRequest $request): string
    {
        $now = new \DateTimeImmutable();
        $this->repository->deleteExpired($now);

        $code = bin2hex(random_bytes(32));
        $this->entityManager->persist(new ApiAuthorizationCode(
            $user,
            ApiTokenIssuer::hashSecret($code),
            $request->clientName,
            $request->redirectUri,
            $request->codeChallenge,
            $request->readOnly,
            $request->lifetime,
            $now->modify(\sprintf('+%d seconds', self::CODE_LIFETIME)),
            $request->administration,
        ));
        $this->entityManager->flush();

        return $code;
    }

    /**
     * The code is consumed by any exchange attempt, successful or not.
     *
     * @return array{token: ApiToken, secret: string, refreshSecret: string|null}|null null for any invalid grant: unknown,
     *                                                                                 consumed or expired code, other redirect
     *                                                                                 URI, wrong verifier, user no longer allowed
     */
    public function exchange(
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $codeVerifier,
        string $redirectUri,
    ): ?array {
        $authorizationCode = $this->repository->findOneByCodeHash(ApiTokenIssuer::hashSecret($code));
        if (null === $authorizationCode || !$this->repository->consume($authorizationCode)) {
            return null;
        }
        if (
            $authorizationCode->getExpiresAt() <= new \DateTimeImmutable()
            || !hash_equals($authorizationCode->getRedirectUri(), $redirectUri)
            || !self::verifierMatches($codeVerifier, $authorizationCode->getCodeChallenge())
        ) {
            return null;
        }

        // Only declared redirect URIs of browser applications are not loopback ones.
        $web = !AuthorizationRequest::isLoopbackRedirectUri($authorizationCode->getRedirectUri());
        $sessionMinutes = $this->isRenewable($authorizationCode->getRedirectUri()) ? 60 * $this->webSessionMaxLifetime : $this->webTokenLifetime;
        try {
            // Checks again ROLE_BACKEND_USER and the UserChecker: the account may have changed.
            return $this->issuer->issue(
                $authorizationCode->getUser(),
                $authorizationCode->getClientName(),
                $web ? ApiTokenOrigin::WEB : ApiTokenOrigin::BROWSER,
                $authorizationCode->isReadOnly(),
                $web ? null : $authorizationCode->getLifetime(),
                $web ? $this->webTokenLifetime : null,
                $authorizationCode->hasAdministration(),
                // From the consent, CODE_LIFETIME seconds before the code expires.
                $web ? $authorizationCode->getExpiresAt()->modify(\sprintf('-%d seconds +%d minutes', self::CODE_LIFETIME, $sessionMinutes)) : null,
                $this->refreshCookie->isUsedBy($authorizationCode->getRedirectUri()),
            );
        } catch (\InvalidArgumentException|AuthenticationException) {
            return null;
        }
    }

    /**
     * Whether the browser application of this redirect URI may renew its token: otherwise, its session ends with it.
     */
    public function isRenewable(string $redirectUri): bool
    {
        return $this->webBearerRotation || $this->refreshCookie->isUsedBy($redirectUri);
    }

    /**
     * RFC 7636 S256: BASE64URL(SHA256(code_verifier)) === code_challenge.
     */
    public static function verifierMatches(#[\SensitiveParameter] string $codeVerifier, string $codeChallenge): bool
    {
        if (1 !== preg_match('#^[A-Za-z0-9._~-]{43,128}$#D', $codeVerifier)) {
            return false;
        }

        return hash_equals($codeChallenge, rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='));
    }
}
