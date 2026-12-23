<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\HttpCache\PurgerInterface;
use ApiPlatform\Symfony\Doctrine\EventListener\PurgeHttpCacheListener;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
use Monolog\LogRecord;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Cache\CompactTagPurger;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Logger\DoctrineHandler;
use RZ\Roadiz\CoreBundle\Message\SearchRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use RZ\Roadiz\CoreBundle\Webhook\WebhookDispatcher;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * External effects of an operation run by TransactionRunner leave only once its
 * transaction is committed, and never when it rolls back.
 */
final class TransactionRunnerTest extends KernelTestCase
{
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->node = $this->createNode();
        $this->effects()->drain();
        $this->transport()->reset();
    }

    public function testFlushFailureSendsNothing(): void
    {
        $name = 'duplicate_setting_'.uniqid();
        try {
            $this->runner()->run(function () use ($name): void {
                $this->dispatchNodeUpdated();
                $this->em()->persist((new Setting())->setName($name));
                $this->em()->persist((new Setting())->setName($name));
            });
            self::fail('The flush must fail on the duplicate setting name.');
        } catch (\Exception) {
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
    }

    public function testRollbackDropsEffects(): void
    {
        try {
            $this->runner()->run(function (): void {
                $this->dispatchNodeUpdated();
                throw new \RuntimeException('Operation failed');
            });
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Operation failed', $exception->getMessage());
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
    }

    public function testEffectsAreSentOnceAfterTheCommit(): void
    {
        $result = $this->runner()->run(function (): string {
            $this->dispatchNodeUpdated();
            $this->dispatchNodeUpdated();
            // A flush inside the transaction commits nothing yet.
            $this->em()->flush();
            self::assertSame([], self::sentMessages());

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));
        self::assertSame(1, $this->sentCount(SearchRealmNodeInheritanceMessage::class));
    }

    public function testOnlyTheOutermostRunSendsEffects(): void
    {
        $this->runner()->run(function (): void {
            $this->runner()->run(fn () => $this->dispatchNodeUpdated());
            self::assertSame([], self::sentMessages());
        });

        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));
    }

    public function testCaughtInnerFailureFailsTheOuterRun(): void
    {
        $webhook = $this->createWebhook();
        try {
            $this->runner()->run(function () use ($webhook): void {
                $this->dispatcher()->dispatch($webhook);
                try {
                    $this->runner()->run(function (): void {
                        $this->dispatchNodeUpdated();
                        throw new \RuntimeException('Inner operation failed');
                    });
                } catch (\RuntimeException) {
                }
            });
            self::fail('The outer run must fail once an inner run failed.');
        } catch (EntityManagerClosed) {
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
        self::assertNull($this->reloadWebhook($webhook)->getLastTriggeredAt());
    }

    public function testServerRollbackKeepsTheFailureAndTheConnectionUsable(): void
    {
        $connection = $this->em()->getConnection();
        try {
            $this->runner()->run(function () use ($connection): void {
                $this->dispatchNodeUpdated();
                $this->runner()->run(function () use ($connection): void {
                    // As a deadlock does: the savepoint of this run is gone.
                    $connection->executeStatement('ROLLBACK');
                    throw new \RuntimeException('Deadlock');
                });
            });
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Deadlock', $exception->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
        $this->effects()->drain();
        self::assertSame([], self::sentMessages());

        self::getContainer()->get(ManagerRegistry::class)->resetManager();
        $this->runner()->run(fn () => $this->dispatchNodeUpdated());
        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));
    }

    public function testFailureLeavesNothingForALaterFlush(): void
    {
        $webhook = $this->createWebhook();
        try {
            $this->runner()->run(function () use ($webhook): void {
                $webhook->setDescription('Rolled back');
                $this->dispatchNodeUpdated();
                throw new \RuntimeException('Operation failed');
            });
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException) {
        }

        // A later flush in the same request (a logger writing to the database, for instance).
        try {
            $this->em()->flush();
            self::fail('The entity manager must be closed after a failed run.');
        } catch (EntityManagerClosed) {
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
        self::assertSame('Deferred effects test', $this->reloadWebhook($webhook)->getDescription());
    }

    /**
     * API Platform purges the HTTP cache during the flush: the purge waits for the commit, so that no concurrent
     * request caches the former state again, and an unreachable proxy does not roll the changes back.
     */
    public function testHttpCacheIsPurgedAfterTheCommitAndNeverFailsTheRun(): void
    {
        $connection = $this->em()->getConnection();
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())->method('purge')->willReturnCallback(function () use ($connection): void {
            self::assertFalse($connection->isTransactionActive());
            throw new \RuntimeException('Proxy unreachable');
        });
        $this->listenToPurges($purger);

        $this->runner()->run(fn () => $this->node->setVisible(!$this->node->isVisible()));

        $visible = $this->node->isVisible();
        $this->em()->clear();
        self::assertSame($visible, $this->em()->find(Node::class, $this->node->getId())?->isVisible());
    }

    public function testRolledBackRunPurgesNothing(): void
    {
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::never())->method('purge');
        $this->listenToPurges($purger);

        try {
            $this->runner()->run(function (): void {
                $this->node->setVisible(!$this->node->isVisible());
                $this->em()->flush();
                throw new \RuntimeException('Operation failed');
            });
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Operation failed', $exception->getMessage());
        }
        $this->effects()->drain();
    }

    /**
     * A failed log insertion closes the entity manager of the logs only, inside the transaction of the run.
     */
    public function testFailedLogInsertionDropsNoEffectAndNextLogsAreWritten(): void
    {
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $message = 'Deferred effects test '.uniqid();

        $this->runner()->run(function () use ($registry): void {
            $this->dispatchNodeUpdated();
            $this->writeLog(str_repeat('c', 100), 'Its channel is too long for the column');
            self::assertFalse($registry->getManager('logger')->isOpen());
        });
        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));

        $this->writeLog('app', $message);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM log WHERE message = ?', [$message]));
        $this->em()->getConnection()->delete('log', ['message' => $message]);
    }

    /**
     * Logs have their own entity manager: writing one proves nothing about the changes of the application.
     */
    public function testWritingALogReleasesNothing(): void
    {
        $compensated = false;
        $this->dispatchNodeUpdated();
        $this->effects()->onRollback(function () use (&$compensated): void {
            $compensated = true;
        });
        $this->em()->persist((new Setting())->setName($name = 'duplicate_setting_'.uniqid()));
        $this->em()->persist((new Setting())->setName($name));

        $this->writeLog('app', $message = 'Deferred effects test '.uniqid());
        self::assertSame([], self::sentMessages(), 'The changes are not flushed yet.');

        try {
            $this->em()->flush();
            self::fail('The flush must fail on the duplicate setting name.');
        } catch (\Exception) {
        }
        $this->writeLog('app', $message);
        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
        self::assertTrue($compensated);
        self::assertSame(2, $this->em()->getConnection()->delete('log', ['message' => $message]));
    }

    public function testRunRefusesATransactionOpenedElsewhere(): void
    {
        $connection = $this->em()->getConnection();
        $connection->beginTransaction();
        try {
            $this->runner()->run(fn () => $this->dispatchNodeUpdated());
            self::fail('A run inside a foreign transaction must be refused.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('did not open', $exception->getMessage());
        } finally {
            $connection->rollBack();
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
    }

    public function testWebhookIsRecordedInTheTransactionAndSentAfterTheCommit(): void
    {
        $webhook = $this->createWebhook();
        $webhookId = $webhook->getId();

        $this->runner()->run(function () use ($webhook): void {
            $this->dispatcher()->dispatch($webhook);
            self::assertSame([], self::sentMessages());
        });

        self::assertSame(1, $this->sentCount(GenericJsonPostMessageInterface::class));
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Webhook::class, $webhookId)?->getLastTriggeredAt());
    }

    public function testOutsideTheRunnerEffectsWaitForTheNextFlush(): void
    {
        $this->dispatchNodeUpdated();
        self::assertSame([], self::sentMessages());

        $this->em()->flush();
        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));
        self::assertSame(1, $this->sentCount(SearchRealmNodeInheritanceMessage::class));
    }

    public function testOutsideTheRunnerEffectsAreSentAtTheEndWhenNoFlushFollows(): void
    {
        $this->dispatchNodeUpdated();
        self::assertSame([], self::sentMessages());

        $this->effects()->drain();
        self::assertSame(1, $this->sentCount(SolrReindexMessage::class));
    }

    public function testOutsideTheRunnerAFailedFlushSendsNothingAtTheEnd(): void
    {
        $this->dispatchNodeUpdated();
        $name = 'duplicate_setting_'.uniqid();
        $this->em()->persist((new Setting())->setName($name));
        $this->em()->persist((new Setting())->setName($name));
        try {
            $this->em()->flush();
            self::fail('The flush must fail on the duplicate setting name.');
        } catch (\Exception) {
        }

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
    }

    public function testWorkerResetDropsWhatNoDrainClaimed(): void
    {
        $this->dispatchNodeUpdated();
        $resetter = self::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();

        $this->effects()->drain();
        self::assertSame([], self::sentMessages());
    }

    private function writeLog(string $channel, string $message): void
    {
        $container = self::getContainer();
        $handler = new DoctrineHandler(
            $container->get(ManagerRegistry::class),
            new TokenStorage(),
            new RequestStack(),
            $container->get(DocumentUrlGeneratorInterface::class),
        );
        $handler->handle(new LogRecord(new \DateTimeImmutable(), $channel, Level::Info, $message));
    }

    private function listenToPurges(PurgerInterface $purger): void
    {
        $container = self::getContainer();
        $this->em()->getEventManager()->addEventListener(['preUpdate', 'onFlush', 'postFlush'], new PurgeHttpCacheListener(
            new CompactTagPurger($purger, $this->effects()),
            $container->get('api_platform.iri_converter'),
            $container->get('api_platform.resource_class_resolver'),
            $container->get('api_platform.property_accessor'),
            null,
            null,
            $container->get('api_platform.metadata.resource.metadata_collection_factory'),
        ));
    }

    /**
     * Reopens the entity manager the way a worker runtime does between requests.
     */
    private function reloadWebhook(Webhook $webhook): Webhook
    {
        $resetter = self::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        self::assertTrue($this->em()->isOpen());

        return $this->em()->find(Webhook::class, $webhook->getId()) ?? throw new \LogicException('Webhook not found.');
    }

    private function dispatchNodeUpdated(): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new NodeUpdatedEvent($this->node));
    }

    /**
     * @param class-string $messageClass
     */
    private function sentCount(string $messageClass): int
    {
        return \count(array_filter(self::sentMessages(), fn (object $message) => $message instanceof $messageClass));
    }

    private function createWebhook(): Webhook
    {
        $webhook = new Webhook();
        $webhook->setDescription('Deferred effects test');
        $webhook->setMessageType(GenericJsonPostMessageInterface::class);
        $webhook->setUri('https://example.com/hook');
        $webhook->setThrottleSeconds(60);
        $this->em()->persist($webhook);
        $this->em()->flush();
        $this->transport()->reset();

        return $webhook;
    }

    private function createNode(): Node
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        return $container->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode();
    }

    private function runner(): TransactionRunner
    {
        return new TransactionRunner(self::getContainer()->get(ManagerRegistry::class), $this->effects());
    }

    private function effects(): DeferredEffects
    {
        return self::getContainer()->get(DeferredEffects::class);
    }

    private function dispatcher(): WebhookDispatcher
    {
        return self::getContainer()->get(WebhookDispatcher::class);
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
