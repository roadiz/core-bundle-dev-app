<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInbox;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * Inbox of the current user, with its unread count.
 *
 * @implements ProviderInterface<AdminInbox>
 *
 * @internal
 */
final readonly class InboxProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private InboxManager $inboxManager,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminInbox
    {
        $user = $this->adminAuthentication->getUser();

        return new AdminInbox($user, $this->inboxManager->countUnread($user));
    }
}
