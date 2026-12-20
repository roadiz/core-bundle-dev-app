<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `failure_handler` of the `json_login` authenticator of the `api_cli` firewall: one answer for
 * every credential or account failure, so that `POST /api/cli/token` does not tell whether an
 * account exists or is disabled, locked or expired.
 *
 * Only two messages are exposed: throttling, and the custom messages thrown once the password
 * and the account status were checked (e.g. "Two-factor authentication code required."). An
 * unknown user is the only failure without a password check: it costs a password hash too, to
 * even out response times. Account status failures come after the password check, so they
 * never cost a second one.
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
        if ($exception->getPrevious() instanceof UserNotFoundException) {
            $this->passwordHasherFactory->getPasswordHasher(User::class)->hash(bin2hex(random_bytes(16)));
        }

        $exposed = $exception instanceof TooManyLoginAttemptsAuthenticationException
            || $exception instanceof CustomUserMessageAuthenticationException;
        $message = $exposed
            ? $this->translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security')
            : $this->translator->trans(self::GENERIC_MESSAGE, [], 'security');

        return new ProblemJsonResponse(Response::HTTP_UNAUTHORIZED, $message);
    }
}
