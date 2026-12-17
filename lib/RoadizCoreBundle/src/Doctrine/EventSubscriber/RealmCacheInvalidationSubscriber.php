<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use ApiPlatform\HttpCache\PurgerInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Realm\RealmNodesBulkWrittenEvent;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Realm decisions cached by RealmResolver are invalidated once a realm, its users
 * or its nodes have been flushed (or a user deleted), so the next request applies them.
 *
 * Public HTTP responses of the nodes whose protection changed (realm joined or left,
 * realm behaviour, type, role or password changed) are purged too: API responses by
 * their node cache tag, reverse proxy pages by their node-sources URL. Node-sources are
 * read as scalars and purged by batches: a realm may hold thousands of them.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class RealmCacheInvalidationSubscriber implements ResetInterface
{
    private const array PROTECTION_FIELDS = ['behaviour', 'type', 'role', 'plainPassword', 'serializationGroup'];

    private bool $realmsChanged = false;
    /** @var array<int|string, int|string> */
    private array $realmIdsToPurge = [];
    /** @var array<int|string, int|string> */
    private array $nodeIdsToPurge = [];
    /** @var array<int, int> nodes of the realm nodes written in bulk during the flush */
    private array $bulkNodeIds = [];

    public function __construct(
        private readonly TagAwareCacheInterface $cache,
        private readonly IriConverterInterface $iriConverter,
        private readonly MessageBusInterface $bus,
        private readonly ReverseProxyCacheLocator $reverseProxyCacheLocator,
        private readonly LoggerInterface $logger,
        private readonly RealmNodeRepository $realmNodeRepository,
        #[Autowire(service: 'api_platform.http_cache.purger')]
        private readonly ?PurgerInterface $purger = null,
        private readonly int $batchSize = 1000,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof Realm) {
                $this->realmsChanged = true;
            } elseif ($entity instanceof RealmNode) {
                $this->realmsChanged = true;
                $this->addNode($entity->getNode());
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof User) {
                $this->realmsChanged = true;
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof RealmNode) {
                $this->realmsChanged = true;
                $this->addNode($entity->getNode());
            } elseif ($entity instanceof Realm) {
                $this->realmsChanged = true;
                $changeSet = $unitOfWork->getEntityChangeSet($entity);
                if (null !== $entity->getId() && [] !== array_intersect(self::PROTECTION_FIELDS, array_keys($changeSet))) {
                    $this->realmIdsToPurge[$entity->getId()] = $entity->getId();
                }
            }
        }

        /** @var PersistentCollection<array-key, object> $collection */
        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            if ($collection->getOwner() instanceof Realm) {
                $this->realmsChanged = true;
            }
        }
    }

    /**
     * After the flush, so that no request caches the decisions computed before it.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $realmsChanged = $this->realmsChanged;
        $realmIds = $this->realmIdsToPurge;
        $nodeIds = $this->nodeIdsToPurge;
        $bulkNodeIds = $this->bulkNodeIds;
        $this->reset();

        if ($realmsChanged) {
            $this->cache->invalidateTags([RealmResolver::CACHE_TAG]);
        }
        // Cache purges must not fail the flush: its changes are committed already.
        try {
            $this->purgeNodeSources($realmIds, []);
            foreach (array_chunk(array_values($nodeIds), max(1, $this->batchSize)) as $chunk) {
                $this->purgeNodeSources([], $chunk);
            }
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
        }
        $this->dispatchBulkWritten(array_values($bulkNodeIds));
    }

    /**
     * Realm nodes written or removed in bulk SQL, without entities, raise no Doctrine event: their writer
     * reports their nodes here. During a flush, realm decisions are invalidated, these nodes purged and
     * RealmNodesBulkWrittenEvent dispatched after it, with the flushed ones; otherwise at once.
     *
     * @param array<int> $nodeIds
     */
    public function purgeNodes(array $nodeIds, bool $flushing = false): void
    {
        if ($flushing) {
            $this->realmsChanged = true;
            foreach ($nodeIds as $nodeId) {
                $this->nodeIdsToPurge[$nodeId] = $nodeId;
                $this->bulkNodeIds[$nodeId] = $nodeId;
            }

            return;
        }
        $this->cache->invalidateTags([RealmResolver::CACHE_TAG]);
        // The realm nodes are written already: a failed purge must not fail their writer.
        try {
            foreach (array_chunk(array_values($nodeIds), max(1, $this->batchSize)) as $chunk) {
                $this->purgeNodeSources([], $chunk);
            }
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
        }
        $this->dispatchBulkWritten(array_values(array_unique($nodeIds)));
    }

    /**
     * Its listeners (search index) must not fail the writer either: the realm nodes are written already.
     *
     * @param list<int> $nodeIds
     */
    private function dispatchBulkWritten(array $nodeIds): void
    {
        if ([] === $nodeIds || null === $this->eventDispatcher) {
            return;
        }
        try {
            $this->eventDispatcher->dispatch(new RealmNodesBulkWrittenEvent($nodeIds));
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
        }
    }

    /**
     * @param array<int|string> $realmIds
     * @param array<int|string> $nodeIds
     */
    private function purgeNodeSources(array $realmIds, array $nodeIds): void
    {
        if (([] === $realmIds && [] === $nodeIds) || (null === $this->purger && [] === $this->reverseProxyCacheLocator->getFrontends())) {
            return;
        }

        $rows = $this->realmNodeRepository->findNodeSourceIdsByRealmsOrNodes($realmIds, $nodeIds);
        /*
         * Node-sources are always API resources (nodes are not by default): their IRIs tag
         * every response serializing them, items, collections and web responses alike.
         * An IRI depends on the node-source class only: it is generated from the class
         * and the id, without hydrating the node-source.
         */
        $classes = $this->realmNodeRepository->getNodeSourceClasses();
        foreach (array_chunk($rows, max(1, $this->batchSize)) as $batch) {
            $iris = [];
            $nodeSourceIds = [];
            foreach ($batch as $row) {
                $nodeSourceIds[] = $row['id'];
                $class = $classes[mb_strtolower($row['nodeTypeName'])] ?? null;
                if (null === $class) {
                    continue;
                }
                try {
                    $iri = $this->iriConverter->getIriFromResource($class, context: ['uri_variables' => ['id' => $row['id']]]);
                } catch (\Throwable $exception) {
                    $this->logger->warning($exception->getMessage());
                    continue;
                }
                if (null !== $iri) {
                    $iris[$iri] = $iri;
                }
            }
            $this->purge($iris, $nodeSourceIds);
        }
    }

    /**
     * Cache purges must not fail the flush that triggered them: its changes are committed already.
     *
     * @param array<string>     $iris
     * @param array<int|string> $nodeSourceIds
     */
    private function purge(array $iris, array $nodeSourceIds): void
    {
        if (null !== $this->purger && [] !== $iris) {
            try {
                $this->purger->purge(array_values($iris));
            } catch (\Throwable $exception) {
                $this->logger->error($exception->getMessage());
            }
        }

        if ([] === $this->reverseProxyCacheLocator->getFrontends()) {
            return;
        }
        // ponytail: one async message per node-source, a batch message if realms ever hold thousands of nodes
        foreach ($nodeSourceIds as $nodeSourceId) {
            try {
                $this->bus->dispatch(new PurgeReverseProxyCacheMessage($nodeSourceId));
            } catch (ExceptionInterface $exception) {
                $this->logger->error($exception->getMessage());
            }
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->realmsChanged = false;
        $this->realmIdsToPurge = [];
        $this->nodeIdsToPurge = [];
        $this->bulkNodeIds = [];
    }

    private function addNode(?Node $node): void
    {
        $id = $node?->getId();
        if (null !== $id) {
            $this->nodeIdsToPurge[$id] = $id;
        }
    }
}
