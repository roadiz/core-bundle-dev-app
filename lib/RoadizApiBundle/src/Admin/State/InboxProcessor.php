<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInbox;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxEntryDescription;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * Marks an inbox entry of the current user (`POST /api/admin/me/inbox/{id}/{read,unread,archive}`,
 * action from `extraProperties.roadiz_api.inbox_action`), or all of them as read
 * (`POST /api/admin/me/inbox/read-all`), through InboxManager.
 *
 * @implements ProcessorInterface<AdminInboxEntry|AdminInbox, AdminInboxEntry|AdminInbox>
 *
 * @internal
 */
final readonly class InboxProcessor implements ProcessorInterface
{
    public const string ACTION = 'roadiz_api.inbox_action';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private InboxManager $inboxManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminInboxEntry|AdminInbox
    {
        $actor = $this->adminAuthentication->getActor();
        $user = $this->adminAuthentication->getUser();

        if ($data instanceof AdminInbox) {
            $this->inboxManager->readAll($actor, $user);

            return new AdminInbox($user, $this->inboxManager->countUnread($user));
        }
        if (!$data instanceof AdminInboxEntry) {
            throw new \LogicException('Only an inbox entry of the current user can be marked here.');
        }

        $entry = $data->getEntity();
        match ($operation->getExtraProperties()[self::ACTION] ?? null) {
            'read' => $this->inboxManager->markRead($actor, $entry),
            'unread' => $this->inboxManager->markUnread($actor, $entry),
            'archive' => $this->inboxManager->archive($actor, $entry),
            default => throw new \LogicException(\sprintf('Unknown inbox action of operation "%s".', $operation->getName())),
        };

        return AdminInboxEntry::fromEntity($entry, new InboxEntryDescription($data->label, $data->href));
    }
}
