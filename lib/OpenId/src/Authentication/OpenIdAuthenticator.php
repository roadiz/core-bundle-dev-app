<?php

declare(strict_types=1);

namespace RZ\Roadiz\OpenId\Authentication;

use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use RZ\Roadiz\JWT\JwtConfigurationFactory;
use RZ\Roadiz\OpenId\Authentication\Provider\JwtRoleStrategy;
use RZ\Roadiz\OpenId\Discovery;
use RZ\Roadiz\OpenId\Exception\DiscoveryNotAvailableException;
use RZ\Roadiz\OpenId\Exception\OpenIdAuthenticationException;
use RZ\Roadiz\OpenId\Exception\OpenIdConfigurationException;
use RZ\Roadiz\OpenId\OAuth2LinkGenerator;
use RZ\Roadiz\OpenId\User\OpenIdAccount;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OpenIdAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;

    private HttpClientInterface $client;

    public function __construct(
        private readonly HttpUtils $httpUtils,
        private readonly ?Discovery $discovery,
        private readonly JwtRoleStrategy $roleStrategy,
        private readonly JwtConfigurationFactory $jwtConfigurationFactory,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        HttpClientInterface $client,
        private readonly string $returnPath,
        private readonly string $defaultRoute,
        private readonly ?string $oauthClientId,
        private readonly ?string $oauthClientSecret,
        private readonly bool $forceSslOnRedirectUri,
        private readonly bool $requiresLocalUsers,
        private readonly string $usernameClaim = 'email',
        private readonly string $targetPathParameter = '_target_path',
        private readonly array $defaultRoles = [],
    ) {
        $this->client = $client->withOptions([
            // You can set any number of default request options.
            'timeout' => 2.0,
            'max_duration' => 10.0,
        ]);
    }

    #[\Override]
    public function supports(Request $request): bool
    {
        return null !== $this->discovery
            && $this->discovery->isValid()
            && $this->httpUtils->checkRequestPath($request, $this->returnPath)
            && $request->query->has('state')
            && ($request->query->has('code') || $request->query->has('error'));
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        if (
            null !== $request->query->get('error')
            && null !== $request->query->get('error_description')
        ) {
            throw new AuthenticationException((string) $request->query->get('error_description'));
        }

        if (null === $this->discovery) {
            throw new DiscoveryNotAvailableException('OpenId discovery service is unavailable, check your configuration.');
        }

        /*
         * Verify CSRF token passed to OAuth2 Service provider,
         * State is an url_encoded string containing the "token" and other
         * optional data
         */
        if (null === $request->query->get('state')) {
            throw new OpenIdAuthenticationException('State is not valid');
        }

        \parse_str((string) $request->query->get('state'), $state);

        /*
         * Validate the CSRF state token to prevent CSRF / open-redirect attacks.
         * The token was embedded by OAuth2LinkGenerator::generate() under the "token" key.
         */
        $stateToken = $state['token'] ?? null;
        if (
            !isset($stateToken)
            || !is_string($stateToken)
            || !$this->csrfTokenManager->isTokenValid(
                new CsrfToken(OAuth2LinkGenerator::OAUTH_STATE_TOKEN, $stateToken)
            )
        ) {
            throw new OpenIdAuthenticationException('OAuth2 state token is invalid or has already been used.');
        }

        /*
         * Fetch _target_path parameter from OAuth2 state
         */
        if (isset($state[$this->targetPathParameter])) {
            $request->query->set($this->targetPathParameter, $state[$this->targetPathParameter]);
        }

        try {
            $tokenEndpoint = $this->discovery->get('token_endpoint');
            $redirectUri = $request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo();

            /*
             * Redirect URI should always use SSL
             */
            if ($this->forceSslOnRedirectUri && str_starts_with($redirectUri, 'http://')) {
                $redirectUri = str_replace('http://', 'https://', $redirectUri);
            }

            if (!\is_string($tokenEndpoint) || empty($tokenEndpoint)) {
                throw new OpenIdConfigurationException('Discovery does not provide a valid token_endpoint.');
            }
            $response = $this->client->request('POST', $tokenEndpoint, [
                'body' => [
                    'code' => $request->query->get('code'),
                    'client_id' => $this->oauthClientId ?? '',
                    'client_secret' => $this->oauthClientSecret ?? '',
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                ],
            ]);
            /** @var array $jsonResponse */
            $jsonResponse = \json_decode(json: $response->getContent(), associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (HttpExceptionInterface $e) {
            /** @var array $jsonResponse */
            $jsonResponse = \json_decode(json: $e->getResponse()->getContent(false), associative: true, flags: JSON_THROW_ON_ERROR);
            $errorTitle = $jsonResponse['error'] ?? $e->getMessage();
            $errorDescription = $jsonResponse['error_description'] ?? '';

            throw new OpenIdAuthenticationException($errorTitle.': '.$errorDescription, $e->getCode(), $e);
        } catch (ExceptionInterface $e) {
            throw new OpenIdAuthenticationException($e->getMessage(), $e->getCode(), $e);
        }

        if (!\is_string($jsonResponse['id_token']) || empty($jsonResponse['id_token'])) {
            throw new OpenIdAuthenticationException('JWT is missing from response.');
        }

        if ('' === $this->usernameClaim) {
            throw new OpenIdAuthenticationException('Username claim is not a valid string.');
        }

        $configuration = $this->jwtConfigurationFactory->create();

        if (null === $configuration) {
            throw new OpenIdAuthenticationException('No JWT configuration available.');
        }

        $jwt = $configuration->parser()->parse($jsonResponse['id_token']);

        if (!$jwt instanceof Plain) {
            throw new OpenIdAuthenticationException('JWT token must be instance of '.Plain::class);
        }

        /*
         * Validate OIDC nonce to prevent ID token replay and injection attacks.
         * OIDC Core 1.0 §3.1.3.7 requires nonce verification. A missing stored
         * nonce is itself rejected — it indicates the flow bypassed generate().
         */
        if (!$request->hasSession()) {
            throw new OpenIdAuthenticationException('No session available for OIDC nonce validation.');
        }
        $storedNonce = $request->getSession()->get(OAuth2LinkGenerator::OAUTH_NONCE_SESSION_KEY);
        $request->getSession()->remove(OAuth2LinkGenerator::OAUTH_NONCE_SESSION_KEY);
        if (null === $storedNonce) {
            throw new OpenIdAuthenticationException('No OIDC nonce found in session; possible replay attack.');
        }
        $jwtNonce = $jwt->claims()->get('nonce', null);
        if (!\is_string($jwtNonce) || !hash_equals($storedNonce, $jwtNonce)) {
            throw new OpenIdAuthenticationException('JWT nonce claim does not match the expected value.');
        }

        if (!$jwt->claims()->has($this->usernameClaim)) {
            throw new OpenIdAuthenticationException('JWT does not contain “'.$this->usernameClaim.'” claim.');
        }

        $username = $jwt->claims()->get($this->usernameClaim);
        if (!\is_string($username) || empty($username)) {
            throw new OpenIdAuthenticationException('JWT “'.$this->usernameClaim.'” claim is not valid.');
        }

        /*
         * If the IdP asserts email_verified=false, the email claim (used as username) is untrustworthy:
         * refuse to link/create a local account on it. A missing claim is not rejected, since some IdPs
         * never send it and this account-linking relies on the email being pre-verified out of band.
         */
        if (false === filter_var($jwt->claims()->get('email_verified', true), FILTER_VALIDATE_BOOLEAN)) {
            throw new OpenIdAuthenticationException('JWT “email_verified” claim is false.');
        }

        /*
         * Validate JWT token in CustomCredentials
         */
        $customCredentials = new CustomCredentials(
            function (Plain $jwt) {
                $kid = $jwt->headers()->get('kid');
                $configuration = $this->jwtConfigurationFactory->create(is_string($kid) ? $kid : null);
                if (null === $configuration) {
                    throw new OpenIdAuthenticationException('No JWT configuration available.');
                }
                $constraints = $configuration->validationConstraints();

                try {
                    $configuration->validator()->assert($jwt, ...$constraints);
                } catch (RequiredConstraintsViolated $e) {
                    throw new OpenIdAuthenticationException($e->getMessage(), 0, $e);
                }

                return true;
            },
            $jwt
        );

        /*
         * If local users are required, we don't need to load user from
         * Identity provider, we can just use local user.
         * But still need to validate JWT token.
         */
        if ($this->requiresLocalUsers) {
            return new Passport(
                new UserBadge($username),
                $customCredentials
            );
        }
        $passport = new Passport(
            new UserBadge($username, fn () =>
                /*
                 * Load user from Identity provider, create a virtual user
                 * with roles configured in config/packages/roadiz_rozier.yaml
                 * and need to validate JWT token.
                 */
                $this->loadUser($jwt->claims()->all(), $username, $jwt)),
            $customCredentials
        );
        $passport->setAttribute('jwt', $jwt);
        $passport->setAttribute('token', !empty($jsonResponse['access_token']) ? $jsonResponse['access_token'] : $jwt->toString());

        return $passport;
    }

    protected function loadUser(array $payload, string $identity, Plain $jwt): UserInterface
    {
        $roles = $this->defaultRoles;
        if ($this->roleStrategy->supports()) {
            $roles = array_merge($roles, $this->roleStrategy->getRoles() ?? []);
        }

        return new OpenIdAccount(
            $identity,
            array_unique($roles),
            $jwt
        );
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate($this->defaultRoute));
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($request->hasSession()) {
            $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);
        }
        $url = $this->urlGenerator->generate($this->defaultRoute);

        return new RedirectResponse($url);
    }
}
