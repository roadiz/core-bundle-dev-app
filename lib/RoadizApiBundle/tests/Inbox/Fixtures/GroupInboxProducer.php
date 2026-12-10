<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures;

use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxEntryDescription;
use RZ\Roadiz\ApiBundle\Inbox\InboxProducerInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Test inbox producer on user groups: a group whose name starts with HIDDEN_PREFIX is not
 * readable by anyone, so its entries are hidden.
 */
final readonly class GroupInboxProducer implements InboxProducerInterface
{
    public const string TYPE = 'test_group';
    public const string HIDDEN_PREFIX = 'inbox-hidden-';

    public function __construct(
        private GroupRepository $groupRepository,
    ) {
    }

    #[\Override]
    public function getType(): string
    {
        return self::TYPE;
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return Group::class;
    }

    #[\Override]
    public function describe(Actor $actor, InboxEntry $entry): ?InboxEntryDescription
    {
        $group = $this->groupRepository->find((int) $entry->getSourceId());
        if (null === $group || str_starts_with($group->getName(), self::HIDDEN_PREFIX)) {
            return null;
        }

        return new InboxEntryDescription($group->getName(), '/api/admin/test_groups/'.$group->getId());
    }
}
