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
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Realm decisions cached by RealmResolver are invalidated once a realm, its users
 * or its nodes have been flushed (or a user deleted), or committed inside
 * TransactionRunner::run(), so the next request applies them.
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

    public function __construct(
        private readonly TagAwareCacheInterface $cache,
        private readonly IriConverterInterface $iriConverter,
        private readonly MessageBusInterface $bus,
        private readonly ReverseProxyCacheLocator $reverseProxyCacheLocator,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'api_platform.http_cache.purger')]
        private readonly ?PurgerInterface $purger = null,
        private readonly ?DeferredEffects $deferredEffects = null,
        private readonly int $batchSize = 1000,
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
     * After the flush (the commit inside TransactionRunner::run()), so that no request caches the decisions
     * computed before it.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $realmsChanged = $this->realmsChanged;
        $realmIds = $this->realmIdsToPurge;
        $nodeIds = $this->nodeIdsToPurge;
        $this->reset();

        if ($realmsChanged) {
            $invalidate = fn () => $this->cache->invalidateTags([RealmResolver::CACHE_TAG]);
            if (null === $this->deferredEffects) {
                $invalidate();
            } else {
                // Inside TransactionRunner::run(), the flush is not the commit yet.
                $this->deferredEffects->afterCommit($invalidate, RealmResolver::CACHE_TAG);
            }
        }
        if ([] === $realmIds && [] === $nodeIds) {
            return;
        }

        $manager = $args->getObjectManager();
        $rows = $manager->getRepository(RealmNode::class)->findNodeSourceIdsByRealmsOrNodes($realmIds, $nodeIds);
        /*
         * Node-sources are always API resources (nodes are not by default): their IRIs tag
         * every response serializing them, items, collections and web responses alike.
         * An IRI depends on the node-source class only: it is generated from the class
         * and the id, without hydrating the node-source.
         */
        $classes = $manager->getClassMetadata(NodesSources::class)->discriminatorMap;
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
            $purge = fn () => $this->purge($iris, $nodeSourceIds);
            if (null === $this->deferredEffects) {
                $purge();
            } else {
                $this->deferredEffects->defer($purge);
            }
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
    }

    private function addNode(?Node $node): void
    {
        $id = $node?->getId();
        if (null !== $id) {
            $this->nodeIdsToPurge[$id] = $id;
        }
    }
}
