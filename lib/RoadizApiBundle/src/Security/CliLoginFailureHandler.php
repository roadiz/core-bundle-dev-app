<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `failure_handler` of the `json_login` authenticator of the `api_cli` firewall: one answer for
 * every credential or account failure, so that `POST /api/cli/token` does not tell whether an
 * account exists or is disabled, locked or expired.
 *
 * Only two messages are exposed: throttling, and the custom messages thrown once the password
 * and the account status were checked (e.g. "Two-factor authentication code required.").
 *
 * As a listener, it also evens out response times: a failure that skipped the password hash costs one too.
 */
final readonly class CliLoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    private const string GENERIC_MESSAGE = 'Invalid credentials.';

    public function __construct(
        private TranslatorInterface $translator,
        private PasswordHasherFactoryInterface $passwordHasherFactory,
    ) {
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $exposed = $exception instanceof TooManyLoginAttemptsAuthenticationException
            || $exception instanceof CustomUserMessageAuthenticationException;
        $message = $exposed
            ? $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security')
            : $this->translator->trans(self::GENERIC_MESSAGE, [], 'security');

        return new ProblemJsonResponse(Response::HTTP_UNAUTHORIZED, $message);
    }

    /**
     * Password hashers answer at once, without hashing, for an account without password, or for an empty or too long
     * password; there is nothing to compare for an unknown user. Throttled attempts are refused before the user is
     * loaded, account status failures come after the password check.
     */
    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $credentials = $event->getPassport()?->getBadge(PasswordCredentials::class);
        if (
            CliTokenSuccessHandler::FIREWALL !== $event->getFirewallName()
            || $event->getException() instanceof TooManyLoginAttemptsAuthenticationException
            || !$credentials instanceof PasswordCredentials
            || $credentials->isResolved()
        ) {
            return;
        }

        $length = \strlen($credentials->getPassword());
        if (0 === $length || $length > PasswordHasherInterface::MAX_PASSWORD_LENGTH || !self::hasPassword($event->getPassport())) {
            $this->passwordHasherFactory->getPasswordHasher(User::class)->hash(bin2hex(random_bytes(16)));
        }
    }

    private static function hasPassword(Passport $passport): bool
    {
        try {
            $user = $passport->getUser();
        } catch (AuthenticationException) {
            return false;
        }

        return $user instanceof PasswordAuthenticatedUserInterface && !\in_array($user->getPassword(), [null, ''], true);
    }
}
