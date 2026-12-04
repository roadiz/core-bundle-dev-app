<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Notifier\EmailChangedNotification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Warn the previous address owner whenever a user email changes, whoever changes it.
 * Notifications are sent only once the flush succeeded and its changes are committed.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::preUpdate)]
#[AsDoctrineListener(event: Events::postFlush)]
final class UserEmailChangedNotificationSubscriber implements ResetInterface
{
    /**
     * @var list<array{User, string, string}> users with their previous email and username, for the current flush only
     */
    private array $pending = [];

    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly ?DeferredEffects $deferredEffects = null,
    ) {
    }

    public function onFlush(): void
    {
        // Drop changes left by a previous flush that failed
        $this->reset();
    }

    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $user = $event->getObject();
        if (!$user instanceof User || !$event->hasChangedField('email')) {
            return;
        }
        $oldEmail = (string) $event->getOldValue('email');
        if ('' === $oldEmail) {
            return;
        }
        // The previous username: it may be the new email (signup accounts) when both change together.
        $username = $event->hasChangedField('username')
            ? (string) $event->getOldValue('username')
            : (string) $user->getUsername();
        $this->pending[] = [$user, $oldEmail, $username];
    }

    public function postFlush(): void
    {
        $pending = $this->pending;
        $this->reset();
        $changedAt = new \DateTimeImmutable();

        foreach ($pending as [$user, $oldEmail, $username]) {
            $send = fn () => $this->send($user, $oldEmail, $username, $changedAt);
            if (null === $this->deferredEffects) {
                $send();
            } else {
                $this->deferredEffects->defer($send);
            }
        }
    }

    private function send(User $user, string $oldEmail, string $username, \DateTimeImmutable $changedAt): void
    {
        try {
            $this->notifier->send(new EmailChangedNotification(
                $user,
                $username,
                $changedAt,
                $this->translator->trans('email.changed.notification', locale: $user->getLocale()),
            ), new Recipient($oldEmail));
        } catch (\Exception $e) {
            // Silent error not to break the email update if mailer is not configured
            $this->logger->error('Unable to send email changed notification', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'entity' => $user,
            ]);
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->pending = [];
    }
}
