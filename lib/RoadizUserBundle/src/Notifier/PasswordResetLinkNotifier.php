<?php

declare(strict_types=1);

namespace RZ\Roadiz\UserBundle\Notifier;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Message\UserPasswordResetLinkNotifyMessage;
use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds a password-reset link (route name or hard-coded frontend URL) and
 * dispatches it asynchronously via the shared UserPasswordResetLinkNotifyMessage.
 * Shared between UserPasswordRequestProcessor (password_request) and
 * UserSignupProcessor (out-of-band notice on a signup collision).
 */
final readonly class PasswordResetLinkNotifier
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private UrlGeneratorInterface $urlGenerator,
        private string $passwordResetUrl,
    ) {
    }

    public function notify(User $user, string $linkLocale, string $subject, string $htmlTemplate, string $textTemplate): void
    {
        $this->messageBus->dispatch(new UserPasswordResetLinkNotifyMessage(
            $user->getId() ?? throw new \RuntimeException('User id is null.'),
            $this->generateResetLink($user, $linkLocale),
            $subject,
            $htmlTemplate,
            $textTemplate,
        ));
    }

    private function generateResetLink(User $user, string $linkLocale): string
    {
        $parameters = [
            'token' => $user->getConfirmationToken(),
            '_locale' => $linkLocale,
        ];

        // Callers log the exception: a route name must never be mailed as a link.
        return LinkTarget::resolve($this->urlGenerator, $this->passwordResetUrl, $parameters)
            ?? throw new RouteNotFoundException(sprintf('No password reset email sent: "%s" is neither an available route nor an absolute URL. Set "roadiz_user.password_reset_url" (USER_PASSWORD_RESET_URL) to the page where users choose their password.', $this->passwordResetUrl));
    }
}
