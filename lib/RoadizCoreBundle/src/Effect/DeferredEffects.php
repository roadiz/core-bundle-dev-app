<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Effect;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds external effects (Messenger messages, emails, HTTP calls, cache purges…)
 * until the database changes they depend on are committed.
 *
 * Listeners call defer() instead of triggering the effect. Inside
 * TransactionRunner::run(), effects run after the outermost commit and are
 * dropped on rollback. Elsewhere, they run on the next flush that is not inside a
 * database transaction or, failing that, at the end of the request, console
 * command or worker message. A closed entity manager means a flush or a run failed
 * and its changes were rolled back: the pending effects are then dropped. The
 * dedicated entity manager of the logs tells nothing about these changes: it neither
 * releases nor drops anything.
 *
 * Effects run in this order: local cache invalidations, HTTP cache purges
 * ($httpPurge), then the others.
 *
 * Effects are not stored across requests: a worker runtime resets this service,
 * dropping anything no drain claimed.
 *
 * onRollback() registers the opposite: a compensation (deleting a file written
 * for the transaction…) that runs only when the changes are proven rolled back,
 * and is dropped otherwise. Leaving an unreferenced file behind is preferred to
 * deleting one the database still references.
 *
 * hasUncommittedWrites() tells shared caches (offspring, realms, URLs, Doctrine result cache…) that an open run
 * flushed changes or deferred an invalidation: until it ends, they must neither read nor write the shared pool.
 */
// Runs after the other postFlush listeners, which may still defer effects.
#[AsDoctrineListener(event: Events::postFlush, priority: -1024)]
final class DeferredEffects implements EventSubscriberInterface, ResetInterface
{
    /** Order of the effects. Invalidations also run when the outcome of the commit is unknown. */
    private const int INVALIDATION = 0;
    private const int HTTP_PURGE = 1;
    private const int EFFECT = 2;

    /**
     * Effects waiting for the next commit.
     *
     * @var array<string, array{\Closure(): mixed, self::*}>
     */
    private array $pending = [];

    /**
     * One buffer per open TransactionRunner::run(), innermost last.
     *
     * @var list<array<string, array{\Closure(): mixed, self::*}>>
     */
    private array $frames = [];

    /**
     * Compensations of each open TransactionRunner::run(), innermost last.
     *
     * @var list<array<string, \Closure(): mixed>>
     */
    private array $compensationFrames = [];

    /**
     * Compensations registered by the current flush outside any run.
     *
     * @var array<string, \Closure(): mixed>
     */
    private array $pendingCompensations = [];

    /**
     * Whether an open TransactionRunner::run() flushed changes or deferred an afterCommit() invalidation.
     */
    private bool $uncommittedWrites = false;

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ManagerRegistry $managerRegistry = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'drain',
            ConsoleEvents::TERMINATE => 'drain',
            WorkerMessageHandledEvent::class => 'drain',
            WorkerMessageFailedEvent::class => 'drain',
        ];
    }

    /**
     * Runs $effect once the current changes are committed.
     *
     * Effects sharing the same $key are deduplicated: the last one deferred
     * replaces the previous ones and moves to the end of the queue. An effect that
     * throws is logged and does not prevent the others from running.
     *
     * Build messages and read entity identifiers before deferring: the closure
     * runs later, possibly after the entity manager was cleared.
     *
     * @param bool $httpPurge whether $effect purges an HTTP cache: it then runs before the other effects, and also when
     *                        the outcome of the commit is unknown, as those of afterCommit()
     */
    public function defer(\Closure $effect, ?string $key = null, bool $httpPurge = false): void
    {
        $this->push([$key ?? '#'.spl_object_id($effect) => [$effect, $httpPurge ? self::HTTP_PURGE : self::EFFECT]]);
    }

    /**
     * Runs $effect once the current TransactionRunner::run() commits, or right away when none is open.
     *
     * For cache invalidations: run before the commit, a concurrent request would cache the state the transaction is
     * replacing again; run at the end of the request, the current request would read a stale cache. Effects sharing
     * the same $key are deduplicated as with defer(). Dropped on rollback, but run when the outcome of the commit is
     * unknown: clearing a cache for nothing is harmless.
     *
     * @param bool $httpPurge whether $effect purges an HTTP cache: it then runs after every local invalidation, or a
     *                        response computed from a former local cache could be stored again
     */
    public function afterCommit(\Closure $effect, ?string $key = null, bool $httpPurge = false): void
    {
        if ([] === $this->frames) {
            $effect();

            return;
        }
        $this->uncommittedWrites = true;
        $this->push([$key ?? '#'.spl_object_id($effect) => [$effect, $httpPurge ? self::HTTP_PURGE : self::INVALIDATION]]);
    }

    /**
     * Whether an open TransactionRunner::run() flushed changes or deferred an afterCommit() invalidation.
     *
     * Until that run ends, shared caches must bypass their pool: what they hold may be stale for this connection,
     * which sees its uncommitted changes, and what they would store could be rolled back. Always false outside a run.
     */
    public function hasUncommittedWrites(): bool
    {
        return $this->uncommittedWrites;
    }

    /**
     * Runs $compensation if the current changes are rolled back, and drops it once they are committed.
     *
     * Inside TransactionRunner::run(), it runs when the run (or an outer run) rolls back. Outside a run, it is
     * tied to the current flush: it runs when that flush fails, and is dropped once a flush succeeds, even
     * inside a database transaction opened elsewhere, whose outcome is unknown. Compensations sharing the same
     * $key are deduplicated; they run in the reverse order of registration, and one that throws is logged.
     */
    public function onRollback(\Closure $compensation, ?string $key = null): void
    {
        $key ??= '#'.spl_object_id($compensation);
        $top = array_key_last($this->compensationFrames);
        if (null === $top) {
            unset($this->pendingCompensations[$key]);
            $this->pendingCompensations[$key] = $compensation;

            return;
        }
        unset($this->compensationFrames[$top][$key]);
        $this->compensationFrames[$top][$key] = $compensation;
    }

    /**
     * @internal tells whether a TransactionRunner::run() is open
     */
    public function isInTransaction(): bool
    {
        return [] !== $this->frames;
    }

    /**
     * @internal called by TransactionRunner when it opens a transaction
     */
    public function begin(): void
    {
        $this->frames[] = [];
        $this->compensationFrames[] = [];
    }

    /**
     * Hands the innermost buffer over to its parent, or to the pending effects
     * when it is the outermost one. TransactionRunner drains them once the
     * database transaction is really committed.
     *
     * @internal called by TransactionRunner after its commit
     */
    public function commit(): void
    {
        $this->push(array_pop($this->frames) ?? []);
        $this->endFrame();
        // Committed for good at the outermost level, still revertible by an outer run otherwise.
        $compensations = array_pop($this->compensationFrames) ?? [];
        $top = array_key_last($this->compensationFrames);
        if (null !== $top) {
            $this->compensationFrames[$top] = array_merge($this->compensationFrames[$top], $compensations);
        }
    }

    /**
     * Drops the effects deferred since the matching begin() and runs its compensations.
     *
     * @internal called by TransactionRunner on rollback
     */
    public function rollback(): void
    {
        array_pop($this->frames);
        $this->endFrame();
        $this->compensate(array_pop($this->compensationFrames) ?? []);
    }

    /**
     * A flush outside any database transaction has committed its changes.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        if (([] !== $this->pending || [] !== $this->pendingCompensations) && $this->isLogManager($args->getObjectManager())) {
            return;
        }
        // This flush succeeded: what it would have to undo is now kept.
        $this->pendingCompensations = [];
        if ([] !== $this->frames) {
            // The connection now sees changes the shared caches do not hold yet.
            $this->uncommittedWrites = true;

            return;
        }
        if ($args->getObjectManager()->getConnection()->isTransactionActive()) {
            return;
        }
        $this->drain();
    }

    /**
     * Drops the effects and the compensations registered since the matching begin(), without running them, except the
     * cache invalidations (afterCommit()) and the HTTP purges.
     *
     * For a COMMIT that failed with an unknown outcome: the server may have committed before the error reached
     * the client, so undoing (deleting a file the database may reference) is not safe, and neither is running
     * the effects of changes that may not exist. Caches may hold the replaced state: clearing them is always safe.
     *
     * @internal called by TransactionRunner when its outermost commit fails
     */
    public function abandon(\Throwable $exception): void
    {
        $invalidations = array_filter(array_pop($this->frames) ?? [], fn (array $effect) => self::EFFECT !== $effect[1]);
        $this->endFrame();
        $compensations = array_pop($this->compensationFrames) ?? [];
        $this->logger->error('Commit failed with an unknown outcome: deferred effects and rollback compensations dropped.', [
            'compensations' => array_keys($compensations),
            'exception' => $exception,
        ]);
        $this->runEffects($invalidations);
    }

    /**
     * Runs pending effects, unless a TransactionRunner transaction is still open.
     * Drops them, and runs the compensations of the failed flush, when an entity manager is closed.
     */
    public function drain(): void
    {
        if ([] !== $this->frames) {
            return;
        }
        if (([] !== $this->pending || [] !== $this->pendingCompensations) && $this->hasClosedEntityManager()) {
            if ([] !== $this->pending) {
                $this->logger->warning('Deferred effects dropped: an entity manager was closed by a failed flush.', [
                    'keys' => array_keys($this->pending),
                ]);
            }
            $this->pending = [];
            $compensations = $this->pendingCompensations;
            $this->pendingCompensations = [];
            $this->compensate($compensations);

            return;
        }
        $this->drainCommitted();
    }

    /**
     * Runs pending effects whatever the state of the entity managers: the changes of the run are committed.
     *
     * @internal called by TransactionRunner after its outermost commit
     */
    public function drainCommitted(): void
    {
        if ([] !== $this->frames) {
            return;
        }
        // No failed flush: nothing is proven rolled back.
        $this->pendingCompensations = [];
        // Effects may defer new effects: run them too.
        while ([] !== $this->pending) {
            $effects = $this->pending;
            $this->pending = [];
            $this->runEffects($effects);
        }
    }

    /**
     * @param array<string, array{\Closure(): mixed, self::*}> $effects
     */
    private function runEffects(array $effects): void
    {
        // Stable: effects of the same kind keep their order.
        uasort($effects, fn (array $a, array $b) => $a[1] <=> $b[1]);
        foreach ($effects as $key => [$effect]) {
            try {
                $effect();
            } catch (\Throwable $exception) {
                $this->logger->error('Deferred effect failed: {message}', [
                    'message' => $exception->getMessage(),
                    'key' => $key,
                    'exception' => $exception,
                ]);
            }
        }
    }

    /**
     * The outermost run is over, committed or not: shared caches may serve again.
     */
    private function endFrame(): void
    {
        if ([] === $this->frames) {
            $this->uncommittedWrites = false;
        }
    }

    /**
     * @param array<string, \Closure(): mixed> $compensations
     */
    private function compensate(array $compensations): void
    {
        foreach (array_reverse($compensations, true) as $key => $compensation) {
            try {
                $compensation();
            } catch (\Throwable $exception) {
                $this->logger->error('Rollback compensation failed: {message}', [
                    'message' => $exception->getMessage(),
                    'key' => $key,
                    'exception' => $exception,
                ]);
            }
        }
    }

    /**
     * A failed flush closes the entity manager without dispatching postFlush.
     */
    private function hasClosedEntityManager(): bool
    {
        foreach ($this->managerRegistry?->getManagers() ?? [] as $manager) {
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen() && !$this->isLogManager($manager)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $manager only stores logs (DoctrineHandler). Projects may store them with the default manager.
     */
    private function isLogManager(ObjectManager $manager): bool
    {
        return $manager === $this->managerRegistry?->getManagerForClass(Log::class)
            && $manager !== $this->managerRegistry->getManager();
    }

    /**
     * Appends effects to the innermost open buffer, or to the pending effects.
     *
     * @param array<string, array{\Closure(): mixed, self::*}> $effects
     */
    private function push(array $effects): void
    {
        $top = array_key_last($this->frames);
        foreach ($effects as $key => $effect) {
            if (null === $top) {
                unset($this->pending[$key]);
                $this->pending[$key] = $effect;
            } else {
                unset($this->frames[$top][$key]);
                $this->frames[$top][$key] = $effect;
            }
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->pending = [];
        $this->frames = [];
        $this->compensationFrames = [];
        $this->pendingCompensations = [];
        $this->uncommittedWrites = false;
    }
}
