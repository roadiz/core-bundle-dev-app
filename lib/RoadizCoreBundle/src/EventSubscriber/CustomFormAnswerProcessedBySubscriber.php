<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Doctrine\ORM\EntityNotFoundException;
use RZ\Roadiz\CoreBundle\Event\User\UserDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\User\UserUsernameChangedEvent;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Custom form answers keep the user identifier of who processed them (CustomFormAnswer::$processedBy) only while the
 * account exists: it follows a renamed user, and is erased (null, the answer stays processed) when the user is
 * deleted. Both events are dispatched by Doctrine during the flush, so whatever deletes or renames the user (back
 * office, API, console), the answers change in its transaction.
 */
final readonly class CustomFormAnswerProcessedBySubscriber implements EventSubscriberInterface
{
    public function __construct(private CustomFormAnswerRepository $customFormAnswerRepository)
    {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            UserDeletedEvent::class => 'onUserDeleted',
            UserUsernameChangedEvent::class => 'onUserUsernameChanged',
        ];
    }

    public function onUserDeleted(UserDeletedEvent $event): void
    {
        try {
            $username = $event->getUser()->getUsername();
        } catch (EntityNotFoundException) {
            // ponytail: a user removed by cascade without being loaded is a lazy object whose row is already gone:
            // its username is unknown here. Users are deleted loaded (back office, API, console), so this is skipped.
            return;
        }
        if ('' !== $username) {
            $this->customFormAnswerRepository->replaceProcessedBy($username, null);
        }
    }

    public function onUserUsernameChanged(UserUsernameChangedEvent $event): void
    {
        $this->customFormAnswerRepository->replaceProcessedBy($event->getOldUsername(), $event->getNewUsername());
    }
}
