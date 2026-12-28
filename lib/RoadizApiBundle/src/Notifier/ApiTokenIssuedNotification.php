<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Notifier;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Email sent to the owner of a newly issued personal API token. The token name is chosen by
 * whoever issued it: templates only print it escaped, never as Markdown.
 *
 * @internal
 */
final class ApiTokenIssuedNotification extends Notification implements EmailNotificationInterface
{
    public function __construct(
        private readonly ApiToken $token,
        string $subject,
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
            ->htmlTemplate('@RoadizApi/email/api_token_issued.html.twig')
            ->textTemplate('@RoadizApi/email/api_token_issued.txt.twig')
            ->subject($this->getSubject())
            ->context([
                'username' => $this->token->getUser()->getUsername(),
                'token_name' => $this->token->getName(),
                'token_origin' => $this->token->getCreatedFrom()->value,
                'token_read_only' => $this->token->isReadOnly(),
                'token_administration' => $this->token->hasAdministration(),
                'token_created_at' => $this->token->getCreatedAt(),
                // Rotations are not notified: the end of the session, not of its first token.
                'token_expires_at' => $this->token->getSessionExpiresAt() ?? $this->token->getExpiresAt(),
            ])
            ->markAsPublic();

        if (null !== $locale = $this->token->getUser()->getLocale()) {
            $email->locale($locale);
        }

        return new EmailMessage($email);
    }
}
