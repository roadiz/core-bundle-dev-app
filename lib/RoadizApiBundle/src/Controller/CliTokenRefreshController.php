<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRotator;
use RZ\Roadiz\ApiBundle\Token\RefreshCookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `POST /api/cli/token/refresh` (public path of the stateless `api_cli` firewall, which authenticates nobody): exchanges
 * the refresh token of the HttpOnly cookie (RefreshCookie) for a new token of the same session, and replaces the cookie
 * (ApiTokenRotator). Only the cookie is read, never the `Authorization` header nor the body. Rate limited per IP.
 *
 * The browser sends the cookie by itself: the `Origin` must be the one of a declared application.
 *
 * @internal
 */
#[AsController]
final readonly class CliTokenRefreshController
{
    public const string LIMITER = 'roadiz_api_cli_refresh';

    public function __construct(
        private ApiTokenRotator $rotator,
        private RefreshCookie $refreshCookie,
        private ?RateLimiterFactoryInterface $refreshLimiter = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $limit = $this->refreshLimiter?->create('ip_'.$request->getClientIp())->consume();
        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }

        $origin = $this->refreshCookie->trustedOrigin($request);
        if (null === $origin) {
            return new ProblemJsonResponse(Response::HTTP_FORBIDDEN, 'Only a same-site browser application declared by the site can refresh its token.');
        }

        $secret = $this->refreshCookie->read($request, $origin);
        $refreshed = null !== $secret ? $this->rotator->refresh($secret) : null;
        if (null === $refreshed) {
            // Same challenge as the `api_admin` firewall.
            $response = new ProblemJsonResponse(Response::HTTP_UNAUTHORIZED, 'Invalid credentials.');
            $response->headers->set('WWW-Authenticate', 'Bearer error="invalid_token",error_description="Invalid credentials."');
            if (null !== $secret) {
                $response->headers->setCookie($this->refreshCookie->clear($request, $origin));
            }

            return $response;
        }

        $response = CliTokenSuccessHandler::tokenResponse($refreshed['token'], $refreshed['secret']);
        $response->headers->setCookie($this->refreshCookie->create(
            $request,
            $origin,
            $refreshed['refreshSecret'],
            $refreshed['token']->getSessionExpiresAt() ?? $refreshed['token']->getExpiresAt(),
        ));

        return $response;
    }
}
