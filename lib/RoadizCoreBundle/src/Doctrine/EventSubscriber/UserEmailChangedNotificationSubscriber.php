<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Mailer\EmailManagerFactory;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Warn the previous address owner whenever a user email changes, whoever changes it.
 * Notifications are sent only once the flush succeeded. They never show the new address.
 */
final class UserEmailChangedNotificationSubscriber implements EventSubscriber, ResetInterface
{
    /**
     * @var list<array{User, string, string}> users with their previous email and username, for the current flush only
     */
    private array $pending = [];

    public function __construct(
        private readonly EmailManagerFactory $emailManagerFactory,
        private readonly Settings $settingsBag,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getSubscribedEvents(): array
    {
        return [
            Events::onFlush,
            Events::preUpdate,
            Events::postFlush,
        ];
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
            : $user->getUsername();
        $this->pending[] = [$user, $oldEmail, $username];
    }

    public function postFlush(): void
    {
        $pending = $this->pending;
        $this->reset();
        if ([] === $pending) {
            return;
        }
        $changedAt = new \DateTimeImmutable();
        $siteName = $this->settingsBag->get('site_name') ?: 'Unnamed site';
        $emailContact = $this->settingsBag->get('email_sender') ?: 'noreply@roadiz.io';

        foreach ($pending as [$user, $oldEmail, $username]) {
            try {
                $emailManager = $this->emailManagerFactory->create();
                $emailManager->setAssignation([
                    'username' => $username,
                    'site' => $siteName,
                    'changedAt' => $changedAt,
                    'locale' => $user->getLocale(),
                ]);
                $emailManager->setEmailTemplate('@RoadizCore/email/users/email_changed_email.html.twig');
                $emailManager->setEmailPlainTextTemplate('@RoadizCore/email/users/email_changed_email.txt.twig');
                $emailManager->setSubject($this->translator->trans('email.changed.notification', [], null, $user->getLocale()));
                $emailManager->setReceiver($oldEmail);
                $emailManager->setSender([$emailContact => $siteName]);
                $emailManager->send();
            } catch (\Exception $e) {
                // Silent error not to break the email update if mailer is not configured
                $this->logger->error('Unable to send email changed notification', [
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                    'entity' => $user,
                ]);
            }
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
