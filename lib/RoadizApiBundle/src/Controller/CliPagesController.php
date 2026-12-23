<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Controller;

use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\ApiBundle\Token\AuthorizationCodeService;
use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\RecentAuthentication;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Back-office pages (firewall `main`) issuing personal API tokens to a command-line client:
 *
 * - `/rz-admin/cli/authorize`: consent page of the browser login flow (authorization code with
 *   PKCE S256, loopback redirection or declared redirect URI of a browser application), the code
 *   is exchanged on `POST /api/cli/token/exchange`;
 * - `/rz-admin/cli/tokens`: creation page for a client without local browser, the secret is shown
 *   once.
 *
 * Both issue a token only with the password typed again (or, for an account without password, a
 * login of less than RecentAuthentication::SUDO_MAX_AGE seconds): a session alone never turns into a token.
 *
 * Both require a back-office User entity, not impersonated, fully authenticated (no remember-me)
 * less than MAX_AUTHENTICATION_AGE seconds ago; otherwise they offer to log in again. Responses
 * are never cached nor framed.
 *
 * @internal
 */
final class CliPagesController extends AbstractController
{
    public const int MAX_AUTHENTICATION_AGE = 900;
    /** Shared with UserManager, which checks the current password of an account changing its credentials. */
    public const string SUDO_LIMITER = 'current_password';

    private const string AUTHORIZE_CSRF = 'roadiz_api_cli_authorize';
    private const string TOKENS_CSRF = 'roadiz_api_cli_tokens';
    private const string REAUTHENTICATE_CSRF = 'roadiz_api_cli_reauthenticate';

    public function __construct(
        private readonly AuthorizationCodeService $authorizationCodes,
        private readonly ApiTokenIssuer $issuer,
        private readonly RecentAuthentication $recentAuthentication,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        #[Autowire('%roadiz_api.admin.token_default_lifetime%')]
        private readonly int $defaultLifetime,
        #[Autowire('%roadiz_api.admin.token_max_lifetime%')]
        private readonly int $maxLifetime,
        /** @var list<string> */
        #[Autowire('%roadiz_api.admin.web_redirect_uris%')]
        private readonly array $webRedirectUris,
        #[Autowire('%roadiz_api.admin.web_token_lifetime%')]
        private readonly int $webTokenLifetime,
        #[Autowire('%roadiz_api.admin.web_session_max_lifetime%')]
        private readonly int $webSessionMaxLifetime,
        private readonly ?RateLimiterFactoryInterface $sudoLimiter = null,
    ) {
    }

    public function authorize(Request $request): Response
    {
        $user = $this->backOfficeUser();
        $parameters = $request->isMethod('POST') ? $request->request->all() : $request->query->all();
        try {
            $authorizationRequest = AuthorizationRequest::fromParameters($parameters, $this->maxLifetime, $this->webRedirectUris);
        } catch (\InvalidArgumentException $exception) {
            // Never redirect to an unchecked redirect_uri (RFC 6749, 4.1.2.1).
            return $this->page('authorize', ['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $reauthenticate = $this->requireRecentAuthentication(
            $request,
            $this->generateUrl('roadiz_api_cli_authorize', $authorizationRequest->toParameters()),
        );
        if (null !== $reauthenticate) {
            return $reauthenticate;
        }

        if (!$request->isMethod('POST')) {
            return $this->consentPage($request, $user, $authorizationRequest);
        }

        if (!$this->isCsrfTokenValid(self::AUTHORIZE_CSRF, $request->request->getString('_token'))) {
            return $this->page('authorize', ['error' => 'api_token.cli.error.form_token'], Response::HTTP_BAD_REQUEST);
        }
        if ('allow' !== $request->request->getString('decision')) {
            return self::secured(new RedirectResponse($authorizationRequest->redirectUrl(['error' => 'access_denied'])));
        }

        $sudoError = $this->checkSudo($request, $user);
        if (null !== $sudoError) {
            return $this->consentPage($request, $user, $authorizationRequest, $sudoError[0], $sudoError[1]);
        }

        $code = $this->authorizationCodes->createCode($user, $authorizationRequest);

        return self::secured(new RedirectResponse($authorizationRequest->redirectUrl(['code' => $code])));
    }

    public function tokens(Request $request): Response
    {
        $user = $this->backOfficeUser();
        $reauthenticate = $this->requireRecentAuthentication($request, $this->generateUrl('roadiz_api_cli_tokens'));
        if (null !== $reauthenticate) {
            return $reauthenticate;
        }

        $values = [
            'name' => $request->request->getString('name', AuthorizationRequest::DEFAULT_CLIENT_NAME),
            'read_only' => '1' === $request->request->getString('read_only'),
            'administration' => '0' !== $request->request->getString('administration'),
            'expires_in' => $request->request->getString('expires_in', (string) $this->defaultLifetime),
        ];
        if (!$request->isMethod('POST')) {
            return $this->tokensPage($user, $values);
        }

        // Single-use form token: submitting the form again (reload, back button) issues nothing.
        $csrfValid = $this->isCsrfTokenValid(self::TOKENS_CSRF, $request->request->getString('_token'));
        $this->csrfTokenManager->removeToken(self::TOKENS_CSRF);
        if (!$csrfValid) {
            return $this->tokensPage($user, $values, 'api_token.cli.error.form_token', Response::HTTP_BAD_REQUEST);
        }

        $sudoError = $this->checkSudo($request, $user);
        if (null !== $sudoError) {
            return $this->tokensPage($user, $values, $sudoError[0], $sudoError[1]);
        }

        if (1 !== preg_match('#^[1-9][0-9]{0,3}$#D', $values['expires_in'])) {
            return $this->tokensPage($user, $values, 'api_token.cli.error.lifetime', Response::HTTP_BAD_REQUEST);
        }
        try {
            ['token' => $token, 'secret' => $secret] = $this->issuer->issue(
                $user,
                $values['name'],
                ApiTokenOrigin::BACKOFFICE,
                $values['read_only'],
                (int) $values['expires_in'],
                administration: $values['administration'],
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->tokensPage($user, $values, $exception->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (AuthenticationException $exception) {
            return $this->tokensPage($user, $values, $exception->getMessageKey(), Response::HTTP_FORBIDDEN);
        }

        return $this->page('tokens', ['token' => $token, 'secret' => $secret]);
    }

    /**
     * Logs the session out, then goes back to the page, which the firewall entry point sends to
     * the login form (the page is kept as the target path). POST with CSRF: a link cannot log
     * a user out.
     */
    public function reauthenticate(Request $request, Security $security): Response
    {
        if (!$this->isCsrfTokenValid(self::REAUTHENTICATE_CSRF, $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Invalid form token.');
        }
        $target = $request->request->getString('target');
        $path = explode('?', $target, 2)[0];
        if (!\in_array($path, [$this->generateUrl('roadiz_api_cli_authorize'), $this->generateUrl('roadiz_api_cli_tokens')], true)) {
            $target = $this->generateUrl('roadiz_api_cli_tokens');
        }

        $logoutResponse = $security->logout(false);
        $response = new RedirectResponse($target);
        foreach ($logoutResponse?->headers->getCookies() ?? [] as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return self::secured($response);
    }

    private function backOfficeUser(): User
    {
        if ($this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException('Personal API tokens are never issued to an impersonated user.');
        }
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('ROLE_BACKEND_USER')) {
            throw $this->createAccessDeniedException('Personal API tokens are only issued to back-office users.');
        }

        return $user;
    }

    private function requireRecentAuthentication(Request $request, string $target): ?Response
    {
        if ($this->isGranted('IS_AUTHENTICATED_FULLY') && $this->recentAuthentication->isRecent($request, self::MAX_AUTHENTICATION_AGE)) {
            return null;
        }

        return $this->page('reauthenticate', [
            'target' => $target,
            'csrf_token_id' => self::REAUTHENTICATE_CSRF,
            'max_age' => intdiv(self::MAX_AUTHENTICATION_AGE, 60),
        ]);
    }

    /**
     * @return array{string, int}|null error translation key and status code
     */
    private function checkSudo(Request $request, User $user): ?array
    {
        // No password to type again (e.g. single sign-on account): a very recent login instead.
        if ('' === $user->getPassword()) {
            return $this->recentAuthentication->isRecent($request, RecentAuthentication::SUDO_MAX_AGE)
                ? null
                : ['api_token.cli.error.recent_login', Response::HTTP_FORBIDDEN];
        }

        $limiter = $this->sudoLimiter?->create('user_'.$user->getUserIdentifier());
        if (null !== $limiter && !$limiter->consume()->isAccepted()) {
            return ['api_token.cli.error.too_many_attempts', Response::HTTP_TOO_MANY_REQUESTS];
        }
        if (!$this->passwordHasher->isPasswordValid($user, $request->request->getString('password'))) {
            return ['api_token.cli.error.password', Response::HTTP_FORBIDDEN];
        }
        // Only failed attempts count, like login throttling.
        $limiter?->reset();

        return null;
    }

    private function consentPage(Request $request, User $user, AuthorizationRequest $authorizationRequest, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->page('authorize', [
            'authorization' => $authorizationRequest,
            'host' => $request->getHost(),
            'lifetime' => $authorizationRequest->lifetime ?? $this->defaultLifetime,
            'lifetime_hours' => $authorizationRequest->web ? $this->webTokenLifetime : null,
            'session_hours' => $this->webSessionMaxLifetime,
            'error' => $error,
            'requires_password' => '' !== $user->getPassword(),
            'csrf_token_id' => self::AUTHORIZE_CSRF,
        ], $status);
    }

    /**
     * @param array{name: string, read_only: bool, administration: bool, expires_in: string} $values
     */
    private function tokensPage(User $user, array $values, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->page('tokens', [
            'values' => $values,
            'error' => $error,
            'requires_password' => '' !== $user->getPassword(),
            'max_lifetime' => $this->maxLifetime,
            'csrf_token_id' => self::TOKENS_CSRF,
        ], $status);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function page(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        return self::secured($this->render('@RoadizApi/cli/'.$template.'.html.twig', $parameters, new Response(status: $status)));
    }

    private static function secured(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        // Keep this Cache-Control: the session listener would otherwise replace it.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
