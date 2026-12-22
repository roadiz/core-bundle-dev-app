<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Effect;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Runs an operation in one database transaction, then the external effects it
 * deferred through DeferredEffects.
 *
 * Nested runs share the outermost transaction: only the outermost commit runs
 * the deferred effects. Like EntityManager::wrapInTransaction(), any failure
 * rolls the transaction back, drops the deferred effects and closes the entity
 * manager, at every level: its pending changes can no longer be flushed later in
 * the request, and an outer run whose inner run failed fails too, even when the
 * caller catches the inner exception. A worker runtime reopens the entity manager
 * between requests.
 *
 * A failed outermost COMMIT has an unknown outcome (the connection may drop after the server committed): its
 * deferred effects and its rollback compensations are dropped and logged, none of them runs. Only its cache
 * invalidations do: they are harmless.
 *
 * The outermost run must open the transaction itself: it refuses to start
 * inside a transaction opened elsewhere, whose later rollback could not drop the
 * effects.
 */
final readonly class TransactionRunner
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private DeferredEffects $deferredEffects,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     *
     * @throws \LogicException when a transaction opened outside a run is active
     * @throws \Throwable      whatever $operation, the flush or the commit throws, after rollback
     */
    public function run(\Closure $operation): mixed
    {
        $entityManager = $this->managerRegistry->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException('TransactionRunner requires a Doctrine ORM entity manager.');
        }
        $connection = $entityManager->getConnection();
        if (!$this->deferredEffects->isInTransaction() && $connection->isTransactionActive()) {
            throw new \LogicException('TransactionRunner cannot run inside a database transaction it did not open.');
        }

        $connection->beginTransaction();
        $this->deferredEffects->begin();
        $commitOutcomeUnknown = false;
        try {
            $result = $operation();
            $entityManager->flush();
            // Only the outermost COMMIT reaches the server; a rollback-only transaction is refused before it.
            $commitOutcomeUnknown = 1 === $connection->getTransactionNestingLevel() && !$connection->isRollbackOnly();
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($commitOutcomeUnknown) {
                // The server may have committed before the connection failed: never compensate.
                $this->deferredEffects->abandon($exception);
            } else {
                $this->deferredEffects->rollback();
            }
            try {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            } finally {
                // Its unit of work still holds the rolled-back changes.
                $entityManager->close();
            }
            throw $exception;
        }

        $this->deferredEffects->commit();
        // Still inside an outer run: wait for its commit.
        if (!$connection->isTransactionActive()) {
            $this->deferredEffects->drainCommitted();
        }

        return $result;
    }
}
