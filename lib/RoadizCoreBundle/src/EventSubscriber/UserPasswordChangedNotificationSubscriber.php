<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserPasswordChangedEvent;
use RZ\Roadiz\CoreBundle\Notifier\ResetPasswordNotification;
use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Warn users by email whenever their password changes, so that a
 * compromised session or another account cannot silently take over theirs.
 */
final readonly class UserPasswordChangedNotificationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private NotifierInterface $notifier,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ?DeferredEffects $deferredEffects = null,
        private string $passwordRequestUrl = 'loginRequestPage',
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            UserPasswordChangedEvent::class => 'onUserPasswordChanged',
        ];
    }

    /**
     * The event is dispatched during the flush: the email waits for the commit.
     */
    public function onUserPasswordChanged(UserPasswordChangedEvent $event): void
    {
        $user = $event->getUser();
        $email = $user->getEmail();
        if (empty($email)) {
            return;
        }

        $send = fn () => $this->send($user, $email);
        if (null === $this->deferredEffects) {
            $send();
        } else {
            $this->deferredEffects->defer($send);
        }
    }

    private function send(User $user, string $email): void
    {
        $resetLink = LinkTarget::resolve($this->urlGenerator, $this->passwordRequestUrl);
        if (null === $resetLink) {
            // The warning matters more than its link.
            $this->logger->warning(sprintf('Password changed notification sent without a reset link: "%s" is neither an available route nor an absolute URL. Set "roadiz_core.passwordRequestUrl" to the page where users ask for a password reset.', $this->passwordRequestUrl));
        }

        try {
            $this->notifier->send(new ResetPasswordNotification(
                $user,
                $resetLink,
                $this->translator->trans('password.changed.notification', locale: $user->getLocale()),
                ['email'],
                '@RoadizCore/email/users/password_changed_email.html.twig',
                '@RoadizCore/email/users/password_changed_email.txt.twig',
            ), new Recipient($email));
        } catch (\Exception $e) {
            // Silent error not to prevent password update if mailer is not configured
            $this->logger->error('Unable to send password changed notification', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'entity' => $user,
            ]);
        }
    }
}
