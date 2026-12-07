<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Realm decisions cached by RealmResolver are invalidated once a realm, its users
 * or its nodes have been flushed, or committed inside TransactionRunner::run(), so
 * the next request applies them.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class RealmCacheInvalidationSubscriber
{
    private bool $realmsChanged = false;

    public function __construct(
        private readonly TagAwareCacheInterface $cache,
        private readonly ?DeferredEffects $deferredEffects = null,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $entities = [
            ...$unitOfWork->getScheduledEntityInsertions(),
            ...$unitOfWork->getScheduledEntityUpdates(),
            ...$unitOfWork->getScheduledEntityDeletions(),
        ];
        foreach ($entities as $entity) {
            if ($entity instanceof Realm || $entity instanceof RealmNode) {
                $this->realmsChanged = true;

                return;
            }
        }

        /** @var PersistentCollection<array-key, object> $collection */
        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            if ($collection->getOwner() instanceof Realm) {
                $this->realmsChanged = true;

                return;
            }
        }
    }

    /**
     * After the flush (the commit inside TransactionRunner::run()), so that no request caches the decisions
     * computed before it.
     */
    public function postFlush(): void
    {
        if (!$this->realmsChanged) {
            return;
        }
        $this->realmsChanged = false;
        $invalidate = fn () => $this->cache->invalidateTags([RealmResolver::CACHE_TAG]);
        if (null === $this->deferredEffects) {
            $invalidate();

            return;
        }
        // Inside TransactionRunner::run(), the flush is not the commit yet.
        $this->deferredEffects->afterCommit($invalidate, RealmResolver::CACHE_TAG);
    }
}
