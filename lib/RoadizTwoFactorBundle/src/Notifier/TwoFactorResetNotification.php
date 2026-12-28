<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\Notifier;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Sent to a user whose two-factor authentication was reset by someone else.
 */
final class TwoFactorResetNotification extends Notification implements EmailNotificationInterface
{
    public function __construct(
        private readonly User $user,
        private readonly \DateTimeInterface $resetAt,
        string $subject = '',
    ) {
        parent::__construct($subject, ['email']);
    }

    #[\Override]
    public function getChannels(RecipientInterface $recipient): array
    {
        return ['email'];
    }

    #[\Override]
    public function asEmailMessage(EmailRecipientInterface $recipient, ?string $transport = null): EmailMessage
    {
        $email = (new NotificationEmail())
            ->htmlTemplate('@RoadizTwoFactor/email/two_factor_reset_email.html.twig')
            ->textTemplate('@RoadizTwoFactor/email/two_factor_reset_email.txt.twig')
            ->subject($this->getSubject())
            ->context([
                'username' => $this->user->getUsername(),
                'resetAt' => $this->resetAt,
            ])
            ->markAsPublic();

        if (null !== $locale = $this->user->getLocale()) {
            $email->locale($locale);
        }

        return new EmailMessage($email);
    }
}
