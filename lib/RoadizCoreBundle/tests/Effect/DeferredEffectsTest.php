<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Effect;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;

final class DeferredEffectsTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $ran = [];

    private function effect(string $name): \Closure
    {
        return function () use ($name): void {
            $this->ran[] = $name;
        };
    }

    private function postFlushArgs(bool $inTransaction = false): PostFlushEventArgs
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn($inTransaction);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new PostFlushEventArgs($entityManager);
    }

    public function testEffectWaitsForTheNextFlush(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('a'));
        self::assertSame([], $this->ran);

        $effects->postFlush($this->postFlushArgs());
        self::assertSame(['a'], $this->ran);

        $effects->postFlush($this->postFlushArgs());
        $effects->drain();
        self::assertSame(['a'], $this->ran, 'An effect runs only once.');
    }

    public function testFlushInsideATransactionDoesNotRunEffects(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('a'));

        $effects->postFlush($this->postFlushArgs(inTransaction: true));
        self::assertSame([], $this->ran);

        $effects->postFlush($this->postFlushArgs());
        self::assertSame(['a'], $this->ran);
    }

    public function testDrainRunsEffectsWhenNoFlushFollows(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('a'));
        $effects->drain();

        self::assertSame(['a'], $this->ran);
    }

    public function testSameKeyRunsOnceAtItsLastPosition(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('reindex-1'), 'node:1');
        $effects->defer($this->effect('delete-1'), 'delete:1');
        $effects->defer($this->effect('reindex-1-again'), 'node:1');
        $effects->defer($this->effect('anonymous'));
        $effects->defer($this->effect('anonymous'));
        $effects->drain();

        self::assertSame(['delete-1', 'reindex-1-again', 'anonymous', 'anonymous'], $this->ran);
    }

    public function testOnlyTheOutermostCommitHandsEffectsOver(): void
    {
        $effects = new DeferredEffects();
        $effects->begin();
        $effects->defer($this->effect('outer'));
        $effects->begin();
        $effects->defer($this->effect('inner'));
        $effects->commit();

        $effects->postFlush($this->postFlushArgs());
        $effects->drain();
        self::assertSame([], $this->ran, 'Nothing runs while a transaction is still open.');

        $effects->commit();
        $effects->drain();
        self::assertSame(['outer', 'inner'], $this->ran);
    }

    public function testRollbackDropsOnlyTheEffectsOfItsOwnLevel(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('before'));
        $effects->begin();
        $effects->defer($this->effect('outer'));
        $effects->begin();
        $effects->defer($this->effect('inner'));
        $effects->rollback();
        $effects->commit();
        $effects->drain();

        self::assertSame(['before', 'outer'], $this->ran);
    }

    public function testAfterCommitRunsNowOutsideARunAndAtTheOutermostCommitInside(): void
    {
        $effects = new DeferredEffects();
        $effects->afterCommit($this->effect('now'));
        self::assertSame(['now'], $this->ran);

        $effects->begin();
        $effects->afterCommit($this->effect('outer'), 'key');
        $effects->begin();
        $effects->afterCommit($this->effect('inner'), 'key');
        $effects->commit();
        self::assertSame(['now'], $this->ran);
        $effects->commit();
        $effects->drain();
        self::assertSame(['now', 'inner'], $this->ran);

        $effects->begin();
        $effects->afterCommit($this->effect('rolled back'));
        $effects->rollback();
        $effects->drain();
        self::assertSame(['now', 'inner'], $this->ran);
    }

    /**
     * A response computed from a former local cache must not be stored again by an HTTP cache already purged.
     */
    public function testInvalidationsRunBeforeHttpPurgesAndOtherEffects(): void
    {
        $effects = new DeferredEffects();
        $effects->begin();
        $effects->defer($this->effect('message'));
        $effects->afterCommit($this->effect('http purge'), httpPurge: true);
        $effects->afterCommit($this->effect('realms'), 'realms');
        $effects->begin();
        $effects->defer($this->effect('other message'));
        $effects->afterCommit($this->effect('other http purge'), httpPurge: true);
        $effects->afterCommit($this->effect('realms again'), 'realms');
        $effects->commit();
        $effects->commit();
        $effects->drain();

        self::assertSame(['realms again', 'http purge', 'other http purge', 'message', 'other message'], $this->ran);
    }

    /**
     * The manager of the logs is closed by a failed log insertion: the changes of the application are not concerned.
     */
    public function testClosedLogManagerDropsNothing(): void
    {
        $default = $this->createStub(EntityManagerInterface::class);
        $default->method('isOpen')->willReturn(true);
        $logger = $this->createStub(EntityManagerInterface::class);
        $logger->method('isOpen')->willReturn(false);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($default);
        $registry->method('getManagers')->willReturn(['logger' => $logger, 'default' => $default]);
        $registry->method('getManagerForClass')->willReturn($logger);

        $effects = new DeferredEffects(managerRegistry: $registry);
        $effects->defer($this->effect('effect'));
        $effects->onRollback($this->effect('compensation'));
        $effects->drain();

        self::assertSame(['effect'], $this->ran);
    }

    public function testFailingEffectIsLoggedAndOthersStillRun(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            #[\Override]
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $effects = new DeferredEffects($logger);
        $effects->defer(fn () => throw new \RuntimeException('Transport is down'));
        $effects->defer($this->effect('b'));
        $effects->drain();

        self::assertSame(['b'], $this->ran);
        self::assertSame(['error'], $logger->levels);
    }

    public function testEffectDeferredWhileDrainingAlsoRuns(): void
    {
        $effects = new DeferredEffects();
        $effects->defer(function () use ($effects): void {
            $this->ran[] = 'a';
            $effects->defer($this->effect('b'));
        });
        $effects->drain();

        self::assertSame(['a', 'b'], $this->ran);
    }

    /**
     * A failed flush closes the entity manager without postFlush: what it deferred
     * must not leave at the end of the request.
     */
    public function testClosedEntityManagerDropsPendingEffects(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(false);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $entityManager]);

        $effects = new DeferredEffects(managerRegistry: $registry);
        $effects->defer($this->effect('a'));
        $effects->drain();
        self::assertSame([], $this->ran);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $entityManager]);
        $effects = new DeferredEffects(managerRegistry: $registry);
        $effects->defer($this->effect('b'));
        $effects->drain();
        self::assertSame(['b'], $this->ran);
    }

    public function testCompensationRunsOnlyWhenItsRunRollsBack(): void
    {
        $effects = new DeferredEffects();
        $effects->begin();
        $effects->onRollback($this->effect('first'));
        $effects->onRollback($this->effect('second'));
        $effects->rollback();
        self::assertSame(['second', 'first'], $this->ran, 'Compensations run in the reverse order.');

        $effects->begin();
        $effects->onRollback($this->effect('committed'));
        $effects->commit();
        $effects->drain();
        self::assertSame(['second', 'first'], $this->ran, 'The outermost commit drops compensations.');
    }

    public function testInnerCommitKeepsCompensationsForTheOuterRollback(): void
    {
        $effects = new DeferredEffects();
        $effects->begin();
        $effects->onRollback($this->effect('outer'));
        $effects->begin();
        $effects->onRollback($this->effect('inner'), 'file:a');
        $effects->onRollback($this->effect('inner-again'), 'file:a');
        $effects->commit();
        self::assertSame([], $this->ran);

        $effects->rollback();
        self::assertSame(['inner-again', 'outer'], $this->ran);
    }

    public function testCompensationOutsideARunIsDroppedOnceAFlushSucceeds(): void
    {
        $effects = new DeferredEffects();
        $effects->onRollback($this->effect('a'));
        $effects->postFlush($this->postFlushArgs(inTransaction: true));
        $effects->drain();

        self::assertSame([], $this->ran, 'A flush inside a transaction opened elsewhere may be committed: keep the file.');
    }

    public function testCompensationOutsideARunRunsOnlyWhenTheFlushFailed(): void
    {
        $closed = $this->createStub(EntityManagerInterface::class);
        $closed->method('isOpen')->willReturn(false);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $closed]);
        $effects = new DeferredEffects(managerRegistry: $registry);
        $effects->onRollback($this->effect('a'));
        $effects->drain();
        self::assertSame(['a'], $this->ran);

        $open = $this->createStub(EntityManagerInterface::class);
        $open->method('isOpen')->willReturn(true);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $open]);
        $effects = new DeferredEffects(managerRegistry: $registry);
        $effects->onRollback($this->effect('b'));
        $effects->drain();
        $effects->drain();
        self::assertSame(['a'], $this->ran, 'Without a failed flush, nothing is proven rolled back.');
    }

    public function testFailingCompensationIsLoggedAndOthersStillRun(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            #[\Override]
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $effects = new DeferredEffects($logger);
        $effects->begin();
        $effects->onRollback($this->effect('b'));
        $effects->onRollback(fn () => throw new \RuntimeException('Storage is down'));
        $effects->rollback();

        self::assertSame(['b'], $this->ran);
        self::assertSame(['error'], $logger->levels);
    }

    public function testResetDropsEverything(): void
    {
        $effects = new DeferredEffects();
        $effects->defer($this->effect('pending'));
        $effects->onRollback($this->effect('compensation'));
        $effects->begin();
        $effects->defer($this->effect('open'));
        $effects->onRollback($this->effect('open compensation'));
        $effects->reset();
        $effects->drain();
        $effects->rollback();

        self::assertSame([], $this->ran);
    }
}
