<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRotator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\AccessToken\HeaderAccessTokenExtractor;

/**
 * `POST /api/cli/token/rotate` (public path of the stateless `api_cli` firewall, which authenticates nobody): exchanges
 * the token of the `Authorization` header, issued to a browser application, for a new one of the same session
 * (ApiTokenRotator). Refused unless `roadiz_api.admin.web_bearer_rotation` is enabled, and always to an application with
 * a refresh cookie (CliTokenRefreshController). The body is ignored: nothing about the new token is negotiable. Rate limited per IP.
 *
 * Every token that no longer authenticates gets the same 401. The response carries the secret:
 * `Cache-Control: no-store` (AdminResponseHeadersListener).
 *
 * @internal
 */
#[AsController]
final readonly class CliTokenRotateController
{
    public const string LIMITER = 'roadiz_api_cli_rotate';

    public function __construct(
        private ApiTokenRotator $rotator,
        #[Autowire('%roadiz_api.admin.web_bearer_rotation%')]
        private bool $enabled,
        private ?RateLimiterFactoryInterface $rotateLimiter = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            return new ProblemJsonResponse(Response::HTTP_FORBIDDEN, 'Token rotation is disabled on this site.');
        }

        $limit = $this->rotateLimiter?->create('ip_'.$request->getClientIp())->consume();
        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }

        $secret = (new HeaderAccessTokenExtractor())->extractAccessToken($request);
        try {
            $rotated = null !== $secret ? $this->rotator->rotate($secret) : null;
        } catch (\DomainException $exception) {
            return new ProblemJsonResponse(Response::HTTP_FORBIDDEN, $exception->getMessage());
        }
        if (null === $rotated) {
            // Same challenge as the `api_admin` firewall.
            throw new UnauthorizedHttpException('Bearer error="invalid_token",error_description="Invalid credentials."', 'Invalid credentials.');
        }

        return CliTokenSuccessHandler::tokenResponse($rotated['token'], $rotated['secret']);
    }
}
