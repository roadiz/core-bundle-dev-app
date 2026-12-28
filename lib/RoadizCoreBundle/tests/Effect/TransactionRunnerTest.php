<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Effect;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;

/**
 * A failure before the COMMIT is a proven rollback: compensations run. A failed COMMIT has an unknown outcome:
 * the server may have committed, so nothing is compensated, the caches are invalidated and the failure is logged.
 */
final class TransactionRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];
    /** @var list<string> */
    private array $errors = [];
    private DeferredEffects $effects;

    public function testFailureBeforeCommitRunsCompensations(): void
    {
        $runner = $this->createRunner(failingCommit: false);

        $this->runFailing($runner, function () {
            throw new \RuntimeException('Operation failed.');
        });

        self::assertSame(['compensation'], $this->ran);
        self::assertSame([], $this->errors);
    }

    public function testFailedCommitDoesNotCompensate(): void
    {
        $runner = $this->createRunner(failingCommit: true);

        $this->runFailing($runner, fn () => null);

        self::assertSame(['invalidation', 'http purge', 'deferred http purge'], $this->ran, 'Only the invalidations are harmless whatever the outcome.');
        self::assertCount(1, $this->errors);
    }

    /**
     * Another entity manager closed by its own failure (here, every manager reports it is closed) proves nothing about
     * the changes of the run.
     */
    public function testEffectsOfACommittedRunAlwaysLeave(): void
    {
        $runner = $this->createRunner(failingCommit: false);

        $runner->run(function (): void {
            $this->effects->defer(function (): void {
                $this->ran[] = 'effect';
            });
        });

        self::assertSame(['effect'], $this->ran);
        self::assertSame([], $this->errors);
    }

    private function runFailing(TransactionRunner $runner, \Closure $operation): void
    {
        try {
            $runner->run(function () use ($operation) {
                $this->effects->defer(function (): void {
                    $this->ran[] = 'effect';
                });
                $this->effects->afterCommit(function (): void {
                    $this->ran[] = 'http purge';
                }, httpPurge: true);
                $this->effects->defer(function (): void {
                    $this->ran[] = 'deferred http purge';
                }, httpPurge: true);
                $this->effects->afterCommit(function (): void {
                    $this->ran[] = 'invalidation';
                });
                $this->effects->onRollback(function (): void {
                    $this->ran[] = 'compensation';
                });

                return $operation();
            });
            self::fail('The failure must be rethrown.');
        } catch (\RuntimeException) {
        }
        // Nothing left behind for the end of the request either.
        $this->effects->drain();
    }

    private function createRunner(bool $failingCommit): TransactionRunner
    {
        $level = 0;
        $connection = $this->createStub(Connection::class);
        $connection->method('beginTransaction')->willReturnCallback(function () use (&$level): bool {
            ++$level;

            return true;
        });
        $connection->method('getTransactionNestingLevel')->willReturnCallback(function () use (&$level): int {
            return $level;
        });
        $connection->method('isTransactionActive')->willReturnCallback(function () use (&$level): bool {
            return $level > 0;
        });
        $connection->method('isRollbackOnly')->willReturn(false);
        // Like DBAL, the nesting level drops even when the COMMIT fails.
        $connection->method('commit')->willReturnCallback(function () use (&$level, $failingCommit): bool {
            --$level;
            if ($failingCommit) {
                throw new \RuntimeException('Connection lost after COMMIT was sent.');
            }

            return true;
        });
        $connection->method('rollBack')->willReturnCallback(function () use (&$level): bool {
            --$level;

            return true;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('isOpen')->willReturn(false);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($entityManager);
        $registry->method('getManagers')->willReturn([$entityManager]);

        $logger = new class($this->errors) extends AbstractLogger {
            /** @param list<string> $errors */
            public function __construct(private array &$errors)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ('error' === $level) {
                    $this->errors[] = (string) $message;
                }
            }
        };
        $this->effects = new DeferredEffects($logger, $registry);

        return new TransactionRunner($registry, $this->effects);
    }
}
