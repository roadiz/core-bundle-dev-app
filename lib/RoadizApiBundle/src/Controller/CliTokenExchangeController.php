<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Token\AuthorizationCodeService;
use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;
use RZ\Roadiz\ApiBundle\Token\RefreshCookie;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `POST /api/cli/token/exchange` (public path of the stateless `api_cli` firewall): exchanges an
 * authorization code of the browser login flow, with its PKCE `code_verifier` and the same
 * `redirect_uri`, for a personal API token. JSON or form body. Rate limited per IP.
 *
 * A browser application of `web_cookie_redirect_uris` also gets its refresh token, in a cookie only (RefreshCookie).
 *
 * Every invalid grant gets the same answer. The response carries the secret:
 * `Cache-Control: no-store` (AdminResponseHeadersListener).
 *
 * @internal
 */
#[AsController]
final readonly class CliTokenExchangeController
{
    public const string LIMITER = 'roadiz_api_cli_exchange';

    public function __construct(
        private AuthorizationCodeService $authorizationCodes,
        private RefreshCookie $refreshCookie,
        private ?RateLimiterFactoryInterface $exchangeLimiter = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $limit = $this->exchangeLimiter?->create('ip_'.$request->getClientIp())->consume();
        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }

        try {
            $payload = $request->getPayload();
            $code = $payload->get('code');
            $codeVerifier = $payload->get('code_verifier');
            $redirectUri = $payload->get('redirect_uri');
        } catch (BadRequestException) {
            $code = $codeVerifier = $redirectUri = null;
        }
        if (!\is_string($code) || !\is_string($codeVerifier) || !\is_string($redirectUri)) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, 'Send a JSON or form body with "code", "code_verifier" and "redirect_uri" strings.');
        }

        // A form of another site could otherwise leave the cookie of its own session in the browser of the user.
        if ($this->refreshCookie->isUsedBy($redirectUri) && AuthorizationRequest::originOf($redirectUri) !== $this->refreshCookie->trustedOrigin($request)) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, 'This redirect URI uses a refresh cookie: exchange the code from its own origin, on the same site as the API.');
        }

        $issued = $this->authorizationCodes->exchange($code, $codeVerifier, $redirectUri);
        if (null === $issued) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, 'Invalid, expired or already used authorization code.');
        }

        $response = CliTokenSuccessHandler::tokenResponse($issued['token'], $issued['secret']);
        if (null !== $issued['refreshSecret']) {
            $response->headers->setCookie($this->refreshCookie->create(
                $request,
                AuthorizationRequest::originOf($redirectUri),
                $issued['refreshSecret'],
                $issued['token']->getSessionExpiresAt() ?? $issued['token']->getExpiresAt(),
            ));
        }

        return $response;
    }
}
