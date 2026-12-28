<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * `success_handler` of the `json_login` authenticator of the `api_cli` firewall
 * (`POST /api/cli/token`): issues a personal API token once the password (and the 2FA code,
 * when enabled) has been checked. Optional body fields: `name`, `readOnly`, `administration`, `expiresIn` (days).
 *
 * The response carries the secret: `Cache-Control: no-store` (AdminResponseHeadersListener).
 */
final readonly class CliTokenSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public const string FIREWALL = 'api_cli';
    public const string DEFAULT_NAME = 'CLI';

    public function __construct(
        private ApiTokenIssuer $issuer,
    ) {
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return new ProblemJsonResponse(Response::HTTP_FORBIDDEN, 'API tokens are only issued to back-office users.');
        }

        try {
            $data = json_decode($request->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        $data = \is_array($data) ? $data : [];
        $name = $data['name'] ?? self::DEFAULT_NAME;
        $readOnly = $data['readOnly'] ?? false;
        $administration = $data['administration'] ?? true;
        $expiresIn = $data['expiresIn'] ?? null;
        if (!\is_string($name) || !\is_bool($readOnly) || !\is_bool($administration) || (null !== $expiresIn && !\is_int($expiresIn))) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, '"name" must be a string, "readOnly" and "administration" booleans and "expiresIn" an integer number of days.');
        }

        try {
            ['token' => $apiToken, 'secret' => $secret] = $this->issuer->issue($user, $name, ApiTokenOrigin::PASSWORD, $readOnly, $expiresIn, administration: $administration);
        } catch (\InvalidArgumentException $exception) {
            return new ProblemJsonResponse(Response::HTTP_BAD_REQUEST, $exception->getMessage());
        } catch (AuthenticationException $exception) {
            return new ProblemJsonResponse(Response::HTTP_FORBIDDEN, $exception->getMessageKey());
        }

        return self::tokenResponse($apiToken, $secret);
    }

    /**
     * `201 Created` response of a newly issued token, shared by the token endpoints of the
     * `api_cli` firewall.
     */
    public static function tokenResponse(ApiToken $apiToken, #[\SensitiveParameter] string $secret): JsonResponse
    {
        return new JsonResponse([
            'token' => $secret,
            'id' => $apiToken->getId(),
            'name' => $apiToken->getName(),
            'readOnly' => $apiToken->isReadOnly(),
            'administration' => $apiToken->hasAdministration(),
            'createdFrom' => $apiToken->getCreatedFrom()->value,
            'expiresAt' => $apiToken->getExpiresAt()->format(\DATE_ATOM),
            'sessionExpiresAt' => $apiToken->getSessionExpiresAt()?->format(\DATE_ATOM),
        ], Response::HTTP_CREATED);
    }
}
