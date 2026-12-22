<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\ApiBundle\Token\AuthorizationCodeService;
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

        $issued = $this->authorizationCodes->exchange($code, $codeVerifier, $redirectUri);
        if (null === $issued) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, 'Invalid, expired or already used authorization code.');
        }

        return CliTokenSuccessHandler::tokenResponse($issued['token'], $issued['secret']);
    }
}
