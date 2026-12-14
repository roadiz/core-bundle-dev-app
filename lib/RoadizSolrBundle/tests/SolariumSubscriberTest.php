<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\SolrBundle\EventListener\SolariumSubscriber;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class SolariumSubscriberTest extends TestCase
{
    /**
     * @var list<object>
     */
    private array $sent = [];

    private function createSubscriber(bool $deferred = true): SolariumSubscriber
    {
        $this->sent = [];
        $bus = new class($this->sent) implements MessageBusInterface {
            /**
             * @param list<object> $sent
             */
            public function __construct(private array &$sent)
            {
            }

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };

        return new SolariumSubscriber($bus, $deferred ? new DeferredEffects() : null);
    }

    private function postFlushArgs(): PostFlushEventArgs
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));

        return new PostFlushEventArgs($entityManager);
    }

    private function nodeUpdated(int $id): NodeUpdatedEvent
    {
        $node = $this->createMock(Node::class);
        $node->method('getId')->willReturn($id);

        return new NodeUpdatedEvent($node);
    }

    /**
     * Rozier dispatches its node events before flushing, so sending the indexing
     * message right away races the commit: the worker re-reads the node by id and
     * can index the pre-flush state (a just-published source staying `node_status_i:10`
     * in Solr, hence invisible to search).
     */
    public function testIndexingMessageIsHeldBackUntilTheOrmHasCommitted(): void
    {
        $subscriber = $this->createSubscriber();

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $this->assertSame([], $this->sent, 'Nothing may reach the bus before the flush.');

        $subscriber->postFlush($this->postFlushArgs());

        $this->assertCount(1, $this->sent);
        $this->assertInstanceOf(SolrReindexMessage::class, $this->sent[0]);
        $this->assertSame(357, $this->sent[0]->getIdentifier());
    }

    /**
     * TranslateNodeMessageHandler flushes *then* dispatches: no postFlush will ever
     * follow, so the end of the request/worker message has to drain the buffer too.
     */
    public function testBufferIsAlsoDrainedWhenNoFlushFollows(): void
    {
        $subscriber = $this->createSubscriber();

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $subscriber->send();

        $this->assertCount(1, $this->sent);
    }

    /**
     * A worker runtime reuses this instance across requests: a buffer left behind
     * by a request that died must not be sent on behalf of the next one.
     */
    public function testResetDropsWhatNoDrainClaimed(): void
    {
        $subscriber = $this->createSubscriber();

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $subscriber->reset();
        $subscriber->send();

        $this->assertSame([], $this->sent);
    }

    public function testDrainedMessagesAreSentOnlyOnce(): void
    {
        $subscriber = $this->createSubscriber();

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $subscriber->postFlush($this->postFlushArgs());
        $subscriber->postFlush($this->postFlushArgs());
        $subscriber->send();

        $this->assertCount(1, $this->sent);
    }

    public function testSameIndexingMessageIsSentOnce(): void
    {
        $subscriber = $this->createSubscriber();

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));
        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(358));
        $subscriber->postFlush($this->postFlushArgs());

        $this->assertSame([357, 358], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $this->sent));
    }

    public function testWithoutDeferredEffectsMessageIsSentRightAway(): void
    {
        $subscriber = $this->createSubscriber(deferred: false);

        $subscriber->onSolariumNodeUpdate($this->nodeUpdated(357));

        $this->assertCount(1, $this->sent);
        $this->assertInstanceOf(SolrReindexMessage::class, $this->sent[0]);
    }

    /**
     * Realm ids are indexed: nodes gaining or losing a realm, inherited ones
     * included, are reindexed once the flush is committed.
     */
    public function testRealmNodeChangesReindexTheirNodeAfterFlush(): void
    {
        $subscriber = $this->createSubscriber();
        $joined = new RealmNode();
        $joined->setNode($this->createConfiguredMock(Node::class, ['getId' => 12]));
        $left = new RealmNode();
        $left->setNode($this->createConfiguredMock(Node::class, ['getId' => 13]));
        $created = new RealmNode();
        $created->setNode($this->createConfiguredMock(Node::class, ['getId' => null]));

        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([$joined, $created, new \stdClass()]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([$left]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        $subscriber->onFlush(new OnFlushEventArgs($em));
        $this->assertSame([], $this->sent, 'Nothing may reach the bus before the flush.');
        $subscriber->postFlush($this->postFlushArgs());

        $this->assertSame([12, 13], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $this->sent));
    }
}
