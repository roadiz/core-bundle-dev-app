<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Event\Document\DocumentTranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\FilterNodeEvent;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeTaggedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUndeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeVisibilityChangedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\AbstractRealmNodeEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\RealmNodesBulkWrittenEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\Message\SolrDeleteMessage;
use RZ\Roadiz\CoreBundle\SearchEngine\Message\SolrReindexMessage;
use RZ\Roadiz\CoreBundle\SearchEngine\ReservedFieldResolver;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentOutFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use RZ\Roadiz\Documents\Events\FilterDocumentEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class SolariumSubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * Nodes whose realms changed in the flush being committed.
     *
     * @var array<int|string, true>
     */
    private array $realmNodeIds = [];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ?ReservedFieldResolver $reservedFieldResolver = null,
        private readonly ?NodeRepository $nodeRepository = null,
        private readonly int $batchSize = 500,
    ) {
    }

    /**
     * Realm ids are indexed with node-sources: a node joining or leaving a realm is
     * reindexed, inherited realm nodes included (they are saved without any event).
     * A node created in the same flush has no id yet: NodeCreatedEvent indexes it.
     * So are the nodes of a realm whose behaviour changes.
     *
     * Fields holding a realm serialization group are not indexed (see ReservedFieldResolver):
     * when a realm group is created, changed or deleted, the nodes of the node-types holding
     * it are reindexed, with their ancestors aggregating their text.
     */
    public function onFlush(OnFlushEventArgs $event): void
    {
        $unitOfWork = $event->getObjectManager()->getUnitOfWork();
        $groups = [];
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof RealmNode) {
                foreach ($this->getNodeAndAncestorIds($entity->getNode()) as $nodeId) {
                    $this->realmNodeIds[$nodeId] = true;
                }
            }
            if ($entity instanceof Realm) {
                $groups[] = $entity->getSerializationGroup();
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Realm) {
                continue;
            }
            $changeSet = $unitOfWork->getEntityChangeSet($entity);
            if (isset($changeSet['serializationGroup'])) {
                $groups = [...$groups, ...$changeSet['serializationGroup']];
            }
            if (!isset($changeSet['behaviour'])) {
                continue;
            }
            foreach ($entity->getRealmNodes() as $realmNode) {
                foreach ($this->getNodeAndAncestorIds($realmNode->getNode()) as $nodeId) {
                    $this->realmNodeIds[$nodeId] = true;
                }
            }
        }

        $nodeTypeNames = $this->reservedFieldResolver?->getNodeTypeNamesHoldingGroups($groups) ?? [];
        if ([] === $nodeTypeNames) {
            return;
        }
        /** @var NodeRepository $nodeRepository */
        $nodeRepository = $event->getObjectManager()->getRepository(Node::class);
        foreach ($nodeRepository->findIdsWithAncestorsByNodeTypeNames($nodeTypeNames) as $nodeId) {
            $this->realmNodeIds[$nodeId] = true;
        }
    }

    /**
     * Reachable node-sources aggregate the text of their blocks and children in their
     * document (see TreeWalkerIndexingEventSubscriber): when a node realm changes, its
     * ancestors documents are stale too.
     *
     * @return array<int|string>
     */
    private function getNodeAndAncestorIds(Node $node): array
    {
        $ids = [];
        for ($current = $node; $current instanceof Node; $current = $current->getParent()) {
            if (null !== $current->getId()) {
                $ids[] = $current->getId();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * After the commit, so that the worker reads the saved realm nodes.
     */
    public function postFlush(): void
    {
        $nodeIds = array_keys($this->realmNodeIds);
        $this->realmNodeIds = [];
        foreach ($nodeIds as $nodeId) {
            $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $nodeId)));
        }
    }

    public function reset(): void
    {
        $this->realmNodeIds = [];
    }

    public static function getSubscribedEvents(): array
    {
        return [
            NodeUpdatedEvent::class => 'onSolariumNodeUpdate',
            'workflow.node.completed' => ['onSolariumNodeWorkflowComplete'],
            NodeVisibilityChangedEvent::class => 'onSolariumNodeUpdate',
            NodesSourcesUpdatedEvent::class => 'onSolariumSingleUpdate',
            NodesSourcesDeletedEvent::class => 'onSolariumSingleDelete',
            NodeDeletedEvent::class => 'onSolariumNodeDelete',
            NodeUndeletedEvent::class => 'onSolariumNodeUpdate',
            NodeTaggedEvent::class => 'onSolariumNodeUpdate',
            NodeJoinedRealmEvent::class => 'onSolariumRealmNodeUpdate',
            NodeLeftRealmEvent::class => 'onSolariumRealmNodeUpdate',
            RealmNodesBulkWrittenEvent::class => 'onRealmNodesBulkWritten',
            NodeCreatedEvent::class => 'onSolariumNodeUpdate',
            TagUpdatedEvent::class => 'onSolariumTagUpdate', // Possibly too greedy if lots of nodes tagged
            DocumentCreatedEvent::class => 'onSolariumDocumentUpdate',
            DocumentTranslationUpdatedEvent::class => 'onSolariumDocumentUpdate',
            DocumentInFolderEvent::class => 'onSolariumDocumentUpdate',
            DocumentOutFolderEvent::class => 'onSolariumDocumentUpdate',
            DocumentUpdatedEvent::class => 'onSolariumDocumentUpdate',
            DocumentDeletedEvent::class => 'onSolariumDocumentDelete',
            FolderUpdatedEvent::class => 'onSolariumFolderUpdate', // Possibly too greedy if lots of docs tagged
        ];
    }

    /**
     * Realm nodes written in bulk SQL raise no Doctrine event: their nodes, and the ancestors aggregating their text,
     * are reindexed by batches. The event comes once they are written: messages are sent at once.
     */
    public function onRealmNodesBulkWritten(RealmNodesBulkWrittenEvent $event): void
    {
        $sent = [];
        foreach (array_chunk($event->getNodeIds(), max(1, $this->batchSize)) as $chunk) {
            $nodeIds = $this->nodeRepository?->findIdsWithAncestors($chunk) ?? $chunk;
            foreach ($nodeIds as $nodeId) {
                if (isset($sent[$nodeId])) {
                    continue;
                }
                $sent[$nodeId] = true;
                $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $nodeId)));
            }
        }
    }

    /**
     * @param Event $event
     */
    public function onSolariumNodeWorkflowComplete(Event $event): void
    {
        $node = $event->getSubject();
        if ($node instanceof Node) {
            $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $node->getId())));
        }
    }

    /**
     * Update or create Solr document for current Node-source.
     *
     * @param NodesSourcesUpdatedEvent $event
     *
     * @throws \Exception
     */
    public function onSolariumSingleUpdate(NodesSourcesUpdatedEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(NodesSources::class, $event->getNodeSource()->getId())));
    }

    /**
     * Delete solr document for current Node-source.
     *
     * @param NodesSourcesDeletedEvent $event
     */
    public function onSolariumSingleDelete(NodesSourcesDeletedEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrDeleteMessage(NodesSources::class, $event->getNodeSource()->getId())));
    }

    /**
     * Delete solr documents for each Node sources.
     *
     * @param NodeDeletedEvent $event
     */
    public function onSolariumNodeDelete(NodeDeletedEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrDeleteMessage(Node::class, $event->getNode()->getId())));
    }

    /**
     * Update or create solr documents for each Node sources.
     *
     * @param FilterNodeEvent $event
     *
     * @throws \Exception
     */
    public function onSolariumNodeUpdate(FilterNodeEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $event->getNode()->getId())));
    }

    public function onSolariumRealmNodeUpdate(AbstractRealmNodeEvent $event): void
    {
        foreach ($this->getNodeAndAncestorIds($event->getRealmNode()->getNode()) as $nodeId) {
            $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $nodeId)));
        }
    }

    /**
     * Delete solr documents for each Document translation.
     *
     * @param FilterDocumentEvent $event
     */
    public function onSolariumDocumentDelete(FilterDocumentEvent $event): void
    {
        $document = $event->getDocument();
        if ($document instanceof Document) {
            $this->messageBus->dispatch(new Envelope(new SolrDeleteMessage(Document::class, $document->getId())));
        }
    }

    /**
     * Update or create solr documents for each Document translation.
     *
     * @param FilterDocumentEvent $event
     *
     * @throws \Exception
     */
    public function onSolariumDocumentUpdate(FilterDocumentEvent $event): void
    {
        $document = $event->getDocument();
        if ($document instanceof Document) {
            $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Document::class, $document->getId())));
        }
    }

    /**
     * Update solr documents linked to current event Tag.
     *
     * @param TagUpdatedEvent $event
     *
     * @throws \Exception
     * @deprecated This can lead to a timeout if more than 500 nodes use that tag!
     */
    public function onSolariumTagUpdate(TagUpdatedEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Tag::class, $event->getTag()->getId())));
    }

    /**
     * Update solr documents linked to current event Folder.
     *
     * @param FolderUpdatedEvent $event
     *
     * @throws \Exception
     * @deprecated This can lead to a timeout if more than 500 documents use that folder!
     */
    public function onSolariumFolderUpdate(FolderUpdatedEvent $event): void
    {
        $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Folder::class, $event->getFolder()->getId())));
    }
}
