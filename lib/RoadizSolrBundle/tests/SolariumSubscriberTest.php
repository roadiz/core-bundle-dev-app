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
use RZ\Roadiz\CoreBundle\Entity\Realm;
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

    /**
     * Pages aggregate their blocks text: a block gaining or losing a realm leaves stale
     * text in its ancestors documents, which are reindexed too (once each).
     */
    public function testRealmNodeChangesAlsoReindexAncestors(): void
    {
        $subscriber = $this->createSubscriber();
        $page = $this->createConfiguredMock(Node::class, ['getId' => 10]);
        $group = $this->createConfiguredMock(Node::class, ['getId' => 20, 'getParent' => $page]);
        $joined = new RealmNode();
        $joined->setNode($this->createConfiguredMock(Node::class, ['getId' => 30, 'getParent' => $group]));
        $sibling = new RealmNode();
        $sibling->setNode($this->createConfiguredMock(Node::class, ['getId' => 31, 'getParent' => $group]));

        $subscriber->onFlush($this->onFlushArgs(insertions: [$joined, $sibling]));
        $subscriber->postFlush($this->postFlushArgs());

        $this->assertEqualsCanonicalizing([30, 20, 10, 31], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $this->sent));
    }

    public function testRealmBehaviourChangeReindexesItsNodesAndAncestors(): void
    {
        $subscriber = $this->createSubscriber();
        $page = $this->createConfiguredMock(Node::class, ['getId' => 10]);
        $realmNode = new RealmNode();
        $realmNode->setNode($this->createConfiguredMock(Node::class, ['getId' => 30, 'getParent' => $page]));
        $changed = new Realm();
        $changed->getRealmNodes()->add($realmNode);
        $renamed = new Realm();
        $renamed->getRealmNodes()->add($realmNode);

        $subscriber->onFlush($this->onFlushArgs(
            updates: [$changed, $renamed],
            changeSets: [[$changed, ['behaviour' => ['none', 'deny']]], [$renamed, ['name' => ['a', 'b']]]],
        ));
        $subscriber->postFlush($this->postFlushArgs());

        $this->assertEqualsCanonicalizing([30, 10], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $this->sent));
    }

    /**
     * @param list<object>                              $insertions
     * @param list<object>                              $updates
     * @param list<array{object, array<string, mixed>}> $changeSets
     */
    private function onFlushArgs(array $insertions = [], array $updates = [], array $changeSets = []): OnFlushEventArgs
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($insertions);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($updates);
        $unitOfWork->method('getEntityChangeSet')->willReturnMap($changeSets);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        return new OnFlushEventArgs($em);
    }
}
