<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authentication;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

abstract class RoadizAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    private const int LOGGED_USERNAME_MAX_LENGTH = 200;

    public function __construct(
        protected readonly UrlGeneratorInterface $urlGenerator,
        private readonly ManagerRegistry $managerRegistry,
        private readonly LoggerInterface $logger,
        private readonly string $usernamePath = 'username',
        private readonly string $passwordPath = 'password',
    ) {
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $credentials = $this->getCredentials($request);
        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $credentials['username']);

        return new Passport(
            new UserBadge($credentials['username']),
            new PasswordCredentials($credentials['password']),
            [
                new CsrfTokenBadge('authenticate', $request->get('_csrf_token')),
                new RememberMeBadge(),
            ]
        );
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $user = $token->getUser();

        if ($user instanceof User) {
            $user->setLastLogin(new \DateTime('now'));
            $manager = $this->managerRegistry->getManagerForClass(User::class);
            $manager?->flush();
        }

        if ($targetPath = $this->getTargetPath($request->getSession(), $firewallName)) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->getDefaultSuccessPath($request));
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $credentials = $this->getCredentials($request);
        $ipAddress = $request->getClientIp();
        $this->logger->error($exception->getMessage(), [
            'username' => $this->getLoggableUsername($credentials['username']),
            'ipAddress' => $ipAddress,
        ]);

        return parent::onAuthenticationFailure($request, $exception);
    }

    /**
     * Submitted user names are free text: keep one readable line, no longer than a real user name.
     */
    private function getLoggableUsername(string $username): string
    {
        $username = preg_replace('/[\p{C}\p{Z}]+/u', ' ', mb_scrub($username, 'UTF-8')) ?? '';

        return mb_strimwidth(trim($username), 0, self::LOGGED_USERNAME_MAX_LENGTH, '…', 'UTF-8');
    }

    /**
     * Return a JSON 401 for AJAX/JSON requests instead of redirecting them to
     * the HTML login page (which XHR callers cannot follow meaningfully).
     */
    #[\Override]
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if ($this->wantsJsonResponse($request)) {
            return new JsonResponse(
                ['message' => 'Authentication required.'],
                Response::HTTP_UNAUTHORIZED
            );
        }

        return parent::start($request, $authException);
    }

    private function wantsJsonResponse(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || 'json' === $request->getRequestFormat(null)
            || (
                1 === count($request->getAcceptableContentTypes())
                && 'application/json' === $request->getAcceptableContentTypes()[0]
            )
            || ($request->attributes->has('_format') && 'json' === $request->attributes->get('_format'));
    }

    #[\Override]
    abstract protected function getLoginUrl(Request $request): string;

    abstract protected function getDefaultSuccessPath(Request $request): string;

    /**
     * @return array<'username'|'password', string>
     */
    private function getCredentials(Request $request): array
    {
        $credentials = [];
        try {
            $credentials['username'] = $request->request->get($this->usernamePath);

            if (!\is_string($credentials['username'])) {
                throw new BadRequestHttpException(sprintf('The key "%s" must be a string.', $this->usernamePath));
            }

            if (\mb_strlen($credentials['username']) > 4096) {
                throw new BadCredentialsException('Invalid username.');
            }
        } catch (AccessException $e) {
            throw new BadRequestHttpException(sprintf('The key "%s" must be provided.', $this->usernamePath), $e);
        }

        try {
            $credentials['password'] = $request->request->get($this->passwordPath);

            if (!\is_string($credentials['password'])) {
                throw new BadRequestHttpException(sprintf('The key "%s" must be a string.', $this->passwordPath));
            }
        } catch (AccessException $e) {
            throw new BadRequestHttpException(sprintf('The key "%s" must be provided.', $this->passwordPath), $e);
        }

        return $credentials;
    }
}
