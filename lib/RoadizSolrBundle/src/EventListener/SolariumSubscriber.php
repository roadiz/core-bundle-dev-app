<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\Contracts\NodeType\NodeTypeResolverInterface;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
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
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationDeletedEvent;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueRepository;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentOutFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use RZ\Roadiz\Documents\Events\FilterDocumentEvent;
use RZ\Roadiz\SolrBundle\Message\AbstractSolrMessage;
use RZ\Roadiz\SolrBundle\Message\SolrDeleteMessage;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use RZ\Roadiz\SolrBundle\ReservedFieldResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onFlush)]
final readonly class SolariumSubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * Indexing messages wait in DeferredEffects until the unit of work is committed.
     *
     * Rozier dispatches its node events *before* `EntityManager::flush()` — see
     * AbstractAdminController::editAction, where that ordering is deliberate so a
     * listener can still throw. Sending an indexing message straight away is a race
     * against the commit: the async worker re-reads the entity by id and can get
     * there first, indexing the pre-flush state. That is how a freshly published
     * node-source kept `node_status_i:10` in Solr and disappeared from search.
     */
    public function __construct(
        private MessageBusInterface $messageBus,
        private ?DeferredEffects $deferredEffects = null,
        private ?ReservedFieldResolver $reservedFieldResolver = null,
        private ?NodeTypeResolverInterface $nodeTypeResolver = null,
    ) {
    }

    #[\Override]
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
            TranslationDeletedEvent::class => 'onSolariumTranslationDelete',
        ];
    }

    /**
     * Realm ids are indexed with node-sources: a node joining or leaving a realm is
     * reindexed once the flush is committed, inherited realm nodes included (they are
     * saved without any event). So are the nodes of a realm whose behaviour changes.
     *
     * Fields holding a realm serialization group are not indexed (see ReservedFieldResolver):
     * when a realm group is created, changed or deleted, the nodes of the node-types holding
     * it are reindexed, with their ancestors aggregating their text.
     *
     * Attribute values are indexed under their attribute code, when it is searchable, by
     * type: the nodes holding a value of an attribute are reindexed when it is deleted (its
     * values are deleted by the database), or when its code, searchability or type changes.
     * Blocks do not aggregate their attribute values into their ancestors.
     *
     * A node-source or node inserted, changed or deleted leaves stale text in the document
     * of the first reachable ancestor aggregating it, under its former parent too when moved.
     */
    public function onFlush(OnFlushEventArgs $event): void
    {
        $unitOfWork = $event->getObjectManager()->getUnitOfWork();
        foreach ([
            ...$unitOfWork->getScheduledEntityInsertions(),
            ...$unitOfWork->getScheduledEntityUpdates(),
            ...$unitOfWork->getScheduledEntityDeletions(),
        ] as $entity) {
            if ($entity instanceof NodesSources) {
                $entity = $entity->getNode();
            }
            if (!$entity instanceof Node) {
                continue;
            }
            $this->deferAggregatorReindex($entity->getParent());
            $formerParent = $unitOfWork->getEntityChangeSet($entity)['parent'][0] ?? null;
            if ($formerParent instanceof Node) {
                $this->deferAggregatorReindex($formerParent);
            }
        }
        $groups = [];
        $attributes = [];
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof AttributeInterface) {
                $attributes[] = $entity;
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (
                $entity instanceof AttributeInterface
                && [] !== array_intersect_key($unitOfWork->getEntityChangeSet($entity), ['code' => 0, 'searchable' => 0, 'type' => 0])
            ) {
                $attributes[] = $entity;
            }
        }
        if ([] !== $attributes) {
            /** @var AttributeValueRepository $attributeValueRepository */
            $attributeValueRepository = $event->getObjectManager()->getRepository(AttributeValue::class);
            foreach ($attributes as $attribute) {
                foreach ($attributeValueRepository->findNodeIdsByAttribute($attribute) as $nodeId) {
                    $this->defer(new SolrReindexMessage(Node::class, $nodeId));
                }
            }
        }

        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            // A node created in the same flush has no id yet: NodeCreatedEvent indexes it.
            if ($entity instanceof RealmNode && null !== $entity->getNode()->getId()) {
                $this->deferNodeReindex($entity->getNode());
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
                $this->deferNodeReindex($realmNode->getNode());
            }
        }

        $nodeTypeNames = $this->reservedFieldResolver?->getNodeTypeNamesHoldingGroups($groups) ?? [];
        if ([] === $nodeTypeNames) {
            return;
        }
        /** @var NodeRepository $nodeRepository */
        $nodeRepository = $event->getObjectManager()->getRepository(Node::class);
        foreach ($nodeRepository->findIdsWithAncestorsByNodeTypeNames($nodeTypeNames) as $nodeId) {
            $this->defer(new SolrReindexMessage(Node::class, $nodeId));
        }
    }

    private function deferNodeReindex(Node $node): void
    {
        if (null !== $node->getId()) {
            $this->defer(new SolrReindexMessage(Node::class, $node->getId()));
        }
        $this->deferAggregatorReindex($node->getParent());
    }

    /**
     * Reachable node-sources aggregate the text of their blocks and children in their
     * document (see TreeWalkerIndexingEventSubscriber), down to their first reachable
     * descendants: a node text is aggregated by its first reachable ancestor only.
     * Without node-type resolver, the parent is reindexed.
     */
    private function deferAggregatorReindex(?Node $node): void
    {
        for (; null !== $node; $node = $node->getParent()) {
            if ($this->nodeTypeResolver?->get($node->getNodeTypeName())?->isReachable() ?? true) {
                if (null !== $node->getId()) {
                    $this->defer(new SolrReindexMessage(Node::class, $node->getId()));
                }

                return;
            }
        }
    }

    /**
     * @deprecated DeferredEffects listens to postFlush itself
     */
    public function postFlush(PostFlushEventArgs $event): void
    {
        $this->deferredEffects?->postFlush($event);
    }

    /**
     * @deprecated use DeferredEffects::drain()
     */
    public function send(): void
    {
        $this->deferredEffects?->drain();
    }

    /**
     * @deprecated DeferredEffects is reset by the kernel itself
     */
    #[\Override]
    public function reset(): void
    {
        $this->deferredEffects?->reset();
    }

    /**
     * The same indexing message deferred twice is sent once. Without
     * DeferredEffects, the message is sent right away.
     */
    private function defer(AbstractSolrMessage $message): void
    {
        if (null === $this->deferredEffects) {
            $this->messageBus->dispatch(new Envelope($message));

            return;
        }
        $identifier = $message->getIdentifier();
        $key = \is_int($identifier) || \is_string($identifier)
            ? $message::class.':'.$message->getClassname().':'.$identifier
            : null;
        $this->deferredEffects->defer(
            fn () => $this->messageBus->dispatch(new Envelope($message)),
            $key,
        );
    }

    public function onSolariumNodeWorkflowComplete(Event $event): void
    {
        $node = $event->getSubject();
        if ($node instanceof Node) {
            $this->defer(new SolrReindexMessage(Node::class, $node->getId()));
        }
    }

    /**
     * Update or create Solr document for current Node-source.
     *
     * @throws \Exception
     */
    public function onSolariumSingleUpdate(NodesSourcesUpdatedEvent $event): void
    {
        $this->defer(new SolrReindexMessage(NodesSources::class, $event->getNodeSource()->getId()));
    }

    /**
     * Delete solr document for current Node-source.
     */
    public function onSolariumSingleDelete(NodesSourcesDeletedEvent $event): void
    {
        $this->defer(new SolrDeleteMessage(NodesSources::class, $event->getNodeSource()->getId()));
    }

    /**
     * Delete solr documents for each Node sources.
     */
    public function onSolariumNodeDelete(NodeDeletedEvent $event): void
    {
        $this->defer(new SolrDeleteMessage(Node::class, $event->getNode()->getId()));
    }

    /**
     * Update or create solr documents for each Node sources.
     *
     * @throws \Exception
     */
    public function onSolariumNodeUpdate(FilterNodeEvent $event): void
    {
        $this->defer(new SolrReindexMessage(Node::class, $event->getNode()->getId()));
    }

    public function onSolariumRealmNodeUpdate(AbstractRealmNodeEvent $event): void
    {
        $this->deferNodeReindex($event->getRealmNode()->getNode());
    }

    /**
     * Realm nodes written in bulk SQL raise no Doctrine event: their nodes are reindexed. The event comes once they
     * are committed: messages are sent at once.
     */
    public function onRealmNodesBulkWritten(RealmNodesBulkWrittenEvent $event): void
    {
        foreach (array_unique($event->getNodeIds()) as $nodeId) {
            $this->messageBus->dispatch(new Envelope(new SolrReindexMessage(Node::class, $nodeId)));
        }
    }

    /**
     * Delete solr documents for each Document translation.
     */
    public function onSolariumDocumentDelete(FilterDocumentEvent $event): void
    {
        $document = $event->getDocument();
        if ($document instanceof Document) {
            $this->defer(new SolrDeleteMessage(Document::class, $document->getId()));
        }
    }

    /**
     * Update or create solr documents for each Document translation.
     *
     * @throws \Exception
     */
    public function onSolariumDocumentUpdate(FilterDocumentEvent $event): void
    {
        $document = $event->getDocument();
        if ($document instanceof Document) {
            $this->defer(new SolrReindexMessage(Document::class, $document->getId()));
        }
    }

    /**
     * Update solr documents linked to current event Tag.
     *
     * @throws \Exception
     *
     * @deprecated This can lead to a timeout if more than 500 nodes use that tag!
     */
    public function onSolariumTagUpdate(TagUpdatedEvent $event): void
    {
        $this->defer(new SolrReindexMessage(Tag::class, $event->getTag()->getId()));
    }

    /**
     * Update solr documents linked to current event Folder.
     *
     * @throws \Exception
     *
     * @deprecated This can lead to a timeout if more than 500 documents use that folder!
     */
    public function onSolariumFolderUpdate(FolderUpdatedEvent $event): void
    {
        $this->defer(new SolrReindexMessage(Folder::class, $event->getFolder()->getId()));
    }

    /**
     * Delete the solr documents of a deleted translation locale, once the deletion is committed.
     */
    public function onSolariumTranslationDelete(TranslationDeletedEvent $event): void
    {
        $this->defer(new SolrDeleteMessage(Translation::class, $event->getTranslation()->getLocale()));
    }
}
