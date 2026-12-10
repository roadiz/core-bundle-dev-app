<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Inbox;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\ApiBundle\Security\InboxEntryVoter;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Writes inbox entries: producers raise, resolve and remove them (raise(), resolve(),
 * removeForSource(), no vote: the producer decides who receives); users mark their own entries
 * as read, unread or archived (voted InboxEntryVoter::EDIT_OWN, refused to read-only actors).
 *
 * At most one open entry per user, type and source (unique key). An entry resolved less than
 * `roadiz_api.inbox.reopen_window` hours ago is opened again instead of a new one, so that a
 * producer does not notify twice for a flapping source.
 */
final readonly class InboxManager
{
    /**
     * @param iterable<InboxProducerInterface> $producers
     */
    public function __construct(
        #[AutowireIterator(InboxProducerInterface::class)]
        private iterable $producers,
        private InboxEntryRepository $inboxEntryRepository,
        private EntityManagerInterface $entityManager,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        #[Autowire(param: 'roadiz_api.inbox.reopen_window')]
        private int $reopenWindowHours,
    ) {
    }

    /**
     * Opens an entry for $user, or updates the count of the open one.
     *
     * Two concurrent calls for the same user, type and source may both create an entry: the second
     * flush then throws a UniqueConstraintViolationException, which closes the EntityManager. Call
     * raise() outside of your business transaction (e.g. after it commits), or tolerate that
     * exception.
     *
     * @throws \InvalidArgumentException for an undeclared type, a source of another class, or a
     *                                   source without an integer identifier
     */
    public function raise(User $user, string $type, object $source, ?int $count = null, InboxPriority $priority = InboxPriority::NORMAL): InboxRaise
    {
        [$sourceClass, $sourceId] = $this->getSourceReference($type, $source);

        // ponytail: no retry nor lock on a concurrent creation (unique key violation reaches the producer);
        // add a retry in a fresh EntityManager if producers raise concurrently for the same source.
        return $this->transactionRunner->run(function () use ($user, $type, $sourceClass, $sourceId, $count, $priority): InboxRaise {
            $entry = $this->inboxEntryRepository->findOpen($user, $type, $sourceClass, $sourceId);
            if (null !== $entry) {
                $entry->update($count);

                return InboxRaise::UPDATED;
            }

            $since = new \DateTimeImmutable(\sprintf('-%d hours', $this->reopenWindowHours));
            $entry = $this->inboxEntryRepository->findReopenable($user, $type, $sourceClass, $sourceId, $since);
            if (null !== $entry) {
                $entry->reopen($count, $priority);

                return InboxRaise::REOPENED;
            }

            $this->entityManager->persist(new InboxEntry($user, $type, $sourceClass, $sourceId, $count, $priority));

            return InboxRaise::CREATED;
        });
    }

    /**
     * Resolves the open entry of $user, if any.
     *
     * @return bool whether an entry was resolved
     *
     * @throws \InvalidArgumentException for an undeclared type or a source of another class
     */
    public function resolve(User $user, string $type, object $source): bool
    {
        [$sourceClass, $sourceId] = $this->getSourceReference($type, $source);

        return $this->transactionRunner->run(function () use ($user, $type, $sourceClass, $sourceId): bool {
            $entry = $this->inboxEntryRepository->findOpen($user, $type, $sourceClass, $sourceId);
            $entry?->resolve();

            return null !== $entry;
        });
    }

    /**
     * Deletes the entries of every user for a source being deleted: call it from the service that
     * deletes the source, in its transaction. The scheduled purge deletes the others (orphans).
     *
     * @return int number of deleted entries
     *
     * @throws \InvalidArgumentException for an undeclared type or a source of another class
     */
    public function removeForSource(string $type, object $source): int
    {
        [$sourceClass, $sourceId] = $this->getSourceReference($type, $source);

        return $this->transactionRunner->run(
            fn (): int => $this->inboxEntryRepository->deleteBySource($type, $sourceClass, $sourceId)
        );
    }

    /**
     * Source class of every declared entry type: entries of another (type, source class) pair are
     * neither listed nor counted.
     *
     * @return array<string, class-string>
     */
    public function getDeclaredSources(): array
    {
        $sources = [];
        foreach ($this->producers as $producer) {
            $sources[$producer->getType()] = $producer->getSourceClass();
        }

        return $sources;
    }

    /**
     * Unread entries of $user of the declared sources, archived ones excluded. Entries hidden from
     * the reader by their producer (describe() returning null) are still counted.
     */
    public function countUnread(User $user): int
    {
        return $this->inboxEntryRepository->countUnread($user, $this->getDeclaredSources());
    }

    /**
     * Label and link of the entry for the actor, or null when hidden: undeclared type, or source
     * no longer readable by the actor.
     */
    public function describe(Actor $actor, InboxEntry $entry): ?InboxEntryDescription
    {
        $producer = $this->findProducer($entry->getType());
        if (null === $producer || $producer->getSourceClass() !== $entry->getSourceClass()) {
            return null;
        }

        return $producer->describe($actor, $entry);
    }

    /**
     * @throws AccessDeniedException|ReadOnlyActorException
     */
    public function markRead(Actor $actor, InboxEntry $entry): void
    {
        $this->edit($actor, $entry, fn () => $entry->markRead());
    }

    /**
     * @throws AccessDeniedException|ReadOnlyActorException
     */
    public function markUnread(Actor $actor, InboxEntry $entry): void
    {
        $this->edit($actor, $entry, fn () => $entry->markUnread());
    }

    /**
     * @throws AccessDeniedException|ReadOnlyActorException
     */
    public function archive(Actor $actor, InboxEntry $entry): void
    {
        $this->edit($actor, $entry, fn () => $entry->archive());
    }

    /**
     * Marks every entry of the actor's user as read.
     *
     * @return int number of entries marked as read
     *
     * @throws AccessDeniedException|ReadOnlyActorException
     */
    public function readAll(Actor $actor, User $user): int
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, InboxEntryVoter::EDIT_OWN, $user);

        return $this->transactionRunner->run(
            fn (): int => $this->inboxEntryRepository->markAllReadOf($user, new \DateTimeImmutable())
        );
    }

    /**
     * @param \Closure(): void $change
     */
    private function edit(Actor $actor, InboxEntry $entry, \Closure $change): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, InboxEntryVoter::EDIT_OWN, $entry);
        $this->transactionRunner->run($change);
    }

    /**
     * @return array{class-string, string} the producer's source class and the source id
     */
    private function getSourceReference(string $type, object $source): array
    {
        $producer = $this->findProducer($type) ?? throw new \InvalidArgumentException(\sprintf('No inbox producer declares the "%s" type.', $type));
        $sourceClass = $producer->getSourceClass();
        if (!$source instanceof $sourceClass) {
            throw new \InvalidArgumentException(\sprintf('An inbox entry of type "%s" needs a %s source, %s given.', $type, $sourceClass, $source::class));
        }
        $identifier = $this->entityManager->getClassMetadata($sourceClass)->getIdentifierValues($source);
        $sourceId = 1 === \count($identifier) ? reset($identifier) : null;
        // Integer only: the purge compares the stored text id to the source id column (a UUID is binary).
        if (!\is_int($sourceId)) {
            throw new \InvalidArgumentException(\sprintf('The source of an inbox entry of type "%s" must be persisted, with a single integer identifier.', $type));
        }

        return [$sourceClass, (string) $sourceId];
    }

    private function findProducer(string $type): ?InboxProducerInterface
    {
        $found = null;
        foreach ($this->producers as $producer) {
            if ($producer->getType() !== $type) {
                continue;
            }
            if (null !== $found) {
                throw new \LogicException(\sprintf('Several inbox producers declare the "%s" type.', $type));
            }
            $found = $producer;
        }

        return $found;
    }
}
