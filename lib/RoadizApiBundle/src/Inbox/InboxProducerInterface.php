<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Inbox;

use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Declares an inbox entry type (`signal`, `assignment`…) and its source entity. Entries are
 * written through InboxManager, which refuses an undeclared type or a source of another class.
 *
 * The producer decides who receives an entry: the inbox does not vote on the source when an
 * entry is raised, only when it is read (describe()).
 *
 * InboxManager::raise() may throw a UniqueConstraintViolationException when two calls create the
 * same entry concurrently: raise outside of your business transaction, or tolerate it.
 *
 * @experimental
 */
#[AutoconfigureTag]
interface InboxProducerInterface
{
    /**
     * Entry type, unique among producers (at most 64 characters), e.g. `signal`.
     */
    public function getType(): string;

    /**
     * Doctrine entity of the sources, with a single integer identifier.
     *
     * @return class-string
     */
    public function getSourceClass(): string;

    /**
     * Label and link of the entry for its recipient, computed with the actor's rights; null when the
     * source is no longer readable by the actor (the entry is then hidden, 404). Never item data.
     */
    public function describe(Actor $actor, InboxEntry $entry): ?InboxEntryDescription;
}
