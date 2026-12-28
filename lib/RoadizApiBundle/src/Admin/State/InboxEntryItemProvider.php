<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;

/**
 * An inbox entry of the current user, or null (404): another user's entry, or one its producer
 * no longer describes for the reader, is not revealed.
 *
 * @implements ProviderInterface<AdminInboxEntry>
 *
 * @internal
 */
final readonly class InboxEntryItemProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private InboxEntryRepository $inboxEntryRepository,
        private InboxManager $inboxManager,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminInboxEntry
    {
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        if (null === $id) {
            return null;
        }
        $entry = $this->inboxEntryRepository->findOneOwnedBy($id, $this->adminAuthentication->getUser());
        if (null === $entry) {
            return null;
        }
        $description = $this->inboxManager->describe($this->adminAuthentication->getActor(), $entry);

        return null !== $description ? AdminInboxEntry::fromEntity($entry, $description) : null;
    }
}
